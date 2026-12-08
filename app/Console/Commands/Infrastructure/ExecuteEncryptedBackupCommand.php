<?php

declare(strict_types=1);

namespace App\Console\Commands\Infrastructure;

use App\Services\Infrastructure\DatabaseDumpService;
use App\Services\Infrastructure\ImmutableBackupService;
use App\Support\Backup\BackupCipher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Takes a real, encrypted, verified database backup.
 *
 * The previous version of this command encrypted a one-line string literal and
 * printed three tick marks; no dump client was ever invoked (the history is in
 * DatabaseDumpService). This one runs the pipeline end to end, and each step
 * refuses to continue when the one before it failed:
 *
 *   1. dump         DatabaseDumpService runs the real client and checks the dump
 *                   for the client's completion marker;
 *   2. compress     gzip, streamed in chunks;
 *   3. encrypt      BackupCipher envelope (authenticated, chunked);
 *   4. fingerprint  a `.sha256` sidecar next to the archive;
 *   5. verify       `backup:verify` reads the archive back (checksum, HMAC,
 *                   decompression, completeness);
 *   6. publish      `latest.json` is written ONLY after verification passed; that
 *                   is the pointer `ops:health` reads;
 *   7. ship         optional: the verified archive and its sidecar are copied to a
 *                   filesystem disk (backup.disk or --disk), typically an object
 *                   store whose bucket enforces immutability (WORM) by default
 *                   retention. The remote size must match, and an existing remote
 *                   object is never overwritten.
 *
 * The plaintext dump and the intermediate gzip exist only as 0600 scratch files
 * inside the private backup directory and are removed in `finally`, whatever
 * happens. A backup that fails verification is removed rather than kept: an
 * archive that cannot be read back is not a backup, and a sync job must not be
 * able to ship it. A backup that verified but could not be shipped is KEPT, the
 * command exits non-zero, and `latest.json` says nothing about an upload.
 */
class ExecuteEncryptedBackupCommand extends Command
{
    private const CHUNK_BYTES = 262144;

    protected $signature = 'backup:execute-encrypted-worm
        {--connection= : Database connection to back up (defaults to the default connection)}
        {--disk= : Filesystem disk to ship the verified archive to (defaults to backup.disk)}
        {--upload : Require the offsite copy: fail before dumping when no disk is configured}
        {--no-upload : Keep the archive local even when backup.disk is configured}
        {--json : Machine-readable result}';

    protected $description = 'Dump, compress, encrypt and verify a database backup (SHA-256 sidecar, latest.json pointer, optional offsite copy).';

    public function handle(ImmutableBackupService $backups): int
    {
        $json = (bool) $this->option('json');
        $connection = $this->option('connection');
        $connection = is_string($connection) && $connection !== '' ? $connection : null;

        $fail = function (string $reason) use ($json): int {
            $json
                ? $this->line((string) json_encode(['status' => 'FAILED', 'reason' => $reason], JSON_UNESCAPED_SLASHES))
                : $this->components->error($reason);

            return self::FAILURE;
        };

        // Refuse before dumping anything: a dump that cannot be encrypted has
        // nowhere safe to go.
        if (! BackupCipher::hasConfiguredKey()) {
            return $fail('No usable backup encryption key: set BACKUP_ENCRYPTION_KEY (>= 32 characters) or BACKUP_ENCRYPTION_KEY_FILE.');
        }

        if ((bool) $this->option('upload') && (bool) $this->option('no-upload')) {
            return $fail('--upload and --no-upload contradict each other: pass one of them.');
        }

        // Same reasoning for the offsite copy: find out now that the disk does not
        // exist, not after an hour of dumping.
        $disk = $this->shipDisk();

        // config/backup.php documents this contract: asking for the upload
        // explicitly without a configured disk is a failure, never a silent skip.
        if ((bool) $this->option('upload') && $disk === null) {
            return $fail('--upload was requested but no backup disk is configured: set BACKUP_DISK or pass --disk.');
        }

        if ($disk !== null && ! is_array(config('filesystems.disks.'.$disk))) {
            return $fail(sprintf('Unknown backup disk "%s": define it in config/filesystems.php or clear BACKUP_DISK.', $disk));
        }

        $directory = rtrim((string) config('backup.path', storage_path('app/backups')), '/\\');

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            return $fail('Unable to create the backup directory.');
        }

        $realDirectory = realpath($directory) ?: $directory;
        $publicRoot = (string) realpath(public_path());

        if ($publicRoot !== '' && ($realDirectory === $publicRoot || str_starts_with($realDirectory, $publicRoot.DIRECTORY_SEPARATOR))) {
            return $fail('Refusing to write a backup inside the web root (BACKUP_PATH).');
        }

        if (! is_writable($directory)) {
            return $fail('The backup directory is not writable by the runtime user.');
        }

        // One backup at a time: two overlapping dumps double the disk pressure
        // and race for the same scratch space. The lock dies with the process.
        $lock = fopen($directory.'/.backup.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return $fail('Another backup is already running.');
        }

        $base = 'backup_lottery_ledger_'.gmdate('Ymd_His');
        $archive = $directory.'/'.$base.'.sql.gz.enc';
        $sidecar = $archive.'.sha256';
        $pointer = $directory.'/latest.json';
        $plain = $directory.'/.'.$base.'.sql.partial';
        $gzipped = $directory.'/.'.$base.'.sql.gz.partial';
        $verified = false;

        try {
            if (is_file($archive)) {
                throw new RuntimeException('Refusing to overwrite an existing archive: '.basename($archive));
            }

            // 1. dump
            $this->scratchFile($plain);
            $dump = DatabaseDumpService::fromConfig()->dump($plain, $connection, function (string $line): void {
                if ($line !== '' && $this->output->isVerbose()) {
                    $this->line($line);
                }
            });

            // 2. compress
            $this->compress($plain, $gzipped);
            @unlink($plain);

            // 3. encrypt
            $backups->encryptFile($gzipped, $archive);
            @unlink($gzipped);
            @chmod($archive, 0600);

            // 4. fingerprint
            $sha256 = hash_file('sha256', $archive);

            if ($sha256 === false || file_put_contents($sidecar, $sha256.'  '.basename($archive).PHP_EOL) === false) {
                throw new RuntimeException('Unable to write the SHA-256 sidecar.');
            }

            // 5. verify
            if (Artisan::call('backup:verify', ['archive' => $archive, '--json' => true]) !== self::SUCCESS) {
                throw new RuntimeException('The new archive failed backup:verify and was removed: '.$this->failedChecks(Artisan::output()));
            }

            $verified = true;

            // 6. publish
            $bytes = (int) filesize($archive);
            $record = [
                'archive' => basename($archive),
                'created_at' => gmdate('c'),
                'sha256' => $sha256,
                'bytes' => $bytes,
                'verified' => true,
                'driver' => $dump['driver'],
                'tables' => $dump['tables'],
            ];

            $this->publishPointer($pointer, $record);

            // 7. ship (optional)
            $shipped = null;

            if ($disk !== null) {
                try {
                    $shipped = $this->ship($disk, $archive, $sidecar);
                } catch (Throwable $error) {
                    throw new RuntimeException(sprintf(
                        'The archive is verified and was kept locally, but shipping it to the "%s" disk failed: %s',
                        $disk,
                        $error->getMessage(),
                    ), 0, $error);
                }

                $this->publishPointer($pointer, $record + ['uploaded' => $shipped]);
            }

            if ($json) {
                $this->line((string) json_encode([
                    'status' => 'OK',
                    'archive' => basename($archive),
                    'sha256' => $sha256,
                    'bytes' => $bytes,
                    'tables' => $dump['tables'],
                    'driver' => $dump['driver'],
                    'uploaded' => $shipped,
                ], JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            $this->components->info('Backup written and verified: '.basename($archive));
            $this->components->twoColumnDetail('SHA-256', $sha256);
            $this->components->twoColumnDetail('Archive size', number_format($bytes).' bytes');
            $this->components->twoColumnDetail('Tables', (string) $dump['tables']);
            $this->components->twoColumnDetail('Location', $directory);

            if ($shipped !== null) {
                $this->components->twoColumnDetail('Shipped to', $shipped['disk'].':'.$shipped['archive']);
            } else {
                $this->components->warn('Nothing was uploaded: set BACKUP_DISK (or pass --disk) to ship the archive and its .sha256 offsite.');
            }

            return self::SUCCESS;
        } catch (Throwable $error) {
            // An archive that failed verification is not a backup, and a sync job
            // must not be able to ship it.
            if (! $verified) {
                @unlink($archive);
                @unlink($sidecar);
            }

            return $fail($error->getMessage());
        } finally {
            foreach ([$plain, $gzipped, $pointer.'.partial'] as $scratch) {
                if (is_file($scratch)) {
                    @unlink($scratch);
                }
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The disk the verified archive is shipped to, or null to keep it local.
     */
    private function shipDisk(): ?string
    {
        if ((bool) $this->option('no-upload')) {
            return null;
        }

        $option = $this->option('disk');
        $disk = is_string($option) && $option !== ''
            ? $option
            : (config('backup.disk') ?? config('backup.upload.disk'));

        return is_string($disk) && trim($disk) !== '' ? trim($disk) : null;
    }

    /**
     * Copy the verified archive and its sidecar to $disk and prove they arrived.
     *
     * An existing remote object is never overwritten: immutable storage would
     * refuse it anyway, and refusing first gives the clearer message. Arrival is
     * checked by size, because that is what every disk can report cheaply.
     *
     * @return array{disk: string, archive: string, sidecar: string, at: string}
     */
    private function ship(string $disk, string $archive, string $sidecar): array
    {
        $filesystem = Storage::disk($disk);
        $prefix = trim((string) config('backup.remote_prefix', config('backup.upload.prefix', 'backups')), '/');
        $remoteArchive = ltrim($prefix.'/'.basename($archive), '/');
        $remoteSidecar = $remoteArchive.'.sha256';

        foreach ([[$archive, $remoteArchive], [$sidecar, $remoteSidecar]] as [$local, $remote]) {
            if ($filesystem->exists($remote)) {
                throw new RuntimeException('a remote object already exists at '.$remote);
            }

            $stream = fopen($local, 'rb');

            if ($stream === false) {
                throw new RuntimeException('unable to read '.basename($local));
            }

            try {
                $written = $filesystem->writeStream($remote, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if ($written === false || $filesystem->size($remote) !== (int) filesize($local)) {
                throw new RuntimeException(sprintf('%s did not arrive intact (the write failed or the stored size differs)', basename($local)));
            }
        }

        return [
            'disk' => $disk,
            'archive' => $remoteArchive,
            'sidecar' => $remoteSidecar,
            'at' => gmdate('c'),
        ];
    }

    /**
     * Create an empty 0600 file, so that every byte written into it afterwards
     * lands in a file that was never readable by anyone else.
     */
    private function scratchFile(string $path): void
    {
        if (@file_put_contents($path, '') === false) {
            throw new RuntimeException('Unable to create a scratch file in the backup directory.');
        }

        @chmod($path, 0600);
    }

    private function compress(string $plain, string $gzipped): void
    {
        $this->scratchFile($gzipped);

        $source = fopen($plain, 'rb');
        $destination = gzopen($gzipped, 'wb6');

        if ($source === false || $destination === false) {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($destination)) {
                gzclose($destination);
            }

            throw new RuntimeException('Unable to open the dump for compression.');
        }

        try {
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);

                if ($chunk === false) {
                    throw new RuntimeException('Failed reading the database dump.');
                }

                if ($chunk !== '' && gzwrite($destination, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Failed compressing the database dump.');
                }
            }
        } finally {
            fclose($source);
            gzclose($destination);
        }
    }

    /**
     * Write the pointer atomically, so a reader never sees half a file.
     *
     * @param  array<string, mixed>  $record
     */
    private function publishPointer(string $pointer, array $record): void
    {
        $partial = $pointer.'.partial';
        $encoded = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($encoded === false || file_put_contents($partial, $encoded.PHP_EOL, LOCK_EX) === false || ! @rename($partial, $pointer)) {
            throw new RuntimeException('Unable to publish latest.json; the archive itself is verified and was kept.');
        }
    }

    /**
     * The failing checks of a `backup:verify --json` report, for the error message.
     */
    private function failedChecks(string $output): string
    {
        $report = json_decode(trim($output), true);

        if (! is_array($report) || ! is_array($report['checks'] ?? null)) {
            return 'no detail available.';
        }

        $failed = [];

        foreach ($report['checks'] as $check) {
            if (is_array($check) && ($check['status'] ?? '') === 'FAILED') {
                $failed[] = ($check['check'] ?? 'check').': '.($check['detail'] ?? '');
            }
        }

        return $failed === [] ? 'no detail available.' : implode(' | ', $failed);
    }
}
