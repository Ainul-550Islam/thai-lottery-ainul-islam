#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * PACK THE LANE FILES
 *
 * One command that makes the one zip needed to finish PCSO 6D: the lane declaration, the draw schedule and the
 * result bridge are written against the source of the digit-game lane, the PCSO lane and the models, config and
 * migrations around them. This packs exactly those source files and nothing else.
 *
 *   php tools/pack-lane-files.php               writes lane-files.zip in the project root
 *   php tools/pack-lane-files.php --out=FILE    writes it elsewhere
 *   php tools/pack-lane-files.php --list        only prints what would be packed; writes nothing
 *   php tools/pack-lane-files.php --root=DIR    packs another project
 *
 * WHAT IT NEVER PACKS
 *   .env files, vendor/, node_modules/, storage/, .git/, keys and certificates, databases, anything that is not
 *   PHP source, any file over 1.5 MB, and any file that contains something that looks like a secret (a live API
 *   key, a private key block, a long password written into the code instead of read from .env). A skipped file is
 *   named on screen with the reason, and the list of what IS packed is printed before anything is written and
 *   saved inside the zip as PACKED_FILES.txt, so nothing leaves your machine without you being able to read it.
 */
if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, "The packer needs PHP 8.1 or newer.\n");
    exit(2);
}

final class LanePacker
{
    /** Largest single file packed, in bytes. */
    private const MAX_FILE_BYTES = 1_500_000;

    /** Most the whole zip may hold, in bytes of source. */
    private const MAX_TOTAL_BYTES = 40_000_000;

    /**
     * What is packed: [directory, pattern the path below it must match or null for every PHP file].
     * The pattern is matched against the file name, or against the whole relative path for tests.
     *
     * @var list<array{0: string, 1: string|null}>
     */
    private const INCLUDE = [
        ['app/Services/LotteryGames', null],
        ['app/DTOs/LotteryGames', null],
        ['app/Services/Lottery', null],
        ['app/Services/Betting', null],
        ['app/Services/Finance', null],
        ['app/Models', null],
        ['app/Enums', null],
        ['app/Exceptions', null],
        ['app/Jobs', null],
        ['app/Console', null],
        ['app/Providers', null],
        ['app/Http/Controllers/Api/V1', null],
        ['app/Http/Responses', null],
        ['app/Http/Support', null],
        ['app/Http/Middleware', null],
        ['config', '~(lottery|game|pcso|place_bet|queue|schedule)~i'],
        ['database/migrations', '~(game|draw|pcso|lottery|bet|wallet|ledger|liability|result|settle)~i'],
        ['database/factories', '~(game|draw|pcso|lottery|bet|wallet|user)~i'],
        ['database/seeders', '~(game|draw|pcso|lottery)~i'],
        ['routes', null],
        ['bootstrap', '~^app\.php$~'],
        ['tests', '~(LotteryGames|Pcso|GameSlip|GameBet|Draw)~i'],
    ];

    /** Directory names never entered. */
    private const SKIP_DIRECTORIES = ['vendor', 'node_modules', 'storage', '.git', '.idea', '.vscode'];

    /** File names never packed, whatever their folder. */
    private const SKIP_FILE_PATTERN = '~(^\.env|\.pem$|\.key$|\.p12$|\.pfx$|\.crt$|^id_rsa|\.sqlite3?$|\.db$)~i';

    /** What a file that holds a secret looks like. */
    private const SECRET_PATTERNS = [
        'a private key block' => '~-----BEGIN (?:[A-Z]+ )?PRIVATE KEY-----~',
        'a live payment key' => '~\b(?:sk|rk)_live_[0-9A-Za-z]{10,}~',
        'an AWS access key' => '~\bAKIA[0-9A-Z]{16}\b~',
        'a Slack token' => '~\bxox[baprs]-[0-9A-Za-z-]{10,}~',
        'a GitHub token' => '~\bgh[pousr]_[0-9A-Za-z]{30,}~',
        'a long password or secret written into the code' => '~[\'"](?:password|passwd|secret|api_?key|access_?token|private_?key|client_?secret)[\'"]\s*=>\s*[\'"][^\'"\s]{12,}[\'"]~i',
    ];

    /** @var list<array{path: string, bytes: int}> */
    private array $packed = [];

    /** @var list<array{path: string, reason: string}> */
    private array $skipped = [];

    public function __construct(private readonly string $root) {}

    /**
     * Decides what is packed and what is skipped.
     *
     * @return array{packed: list<array{path: string, bytes: int}>, skipped: list<array{path: string, reason: string}>}
     */
    public function plan(): array
    {
        $this->packed = [];
        $this->skipped = [];
        $seen = [];

        foreach (self::INCLUDE as [$directory, $pattern]) {
            foreach ($this->phpFilesUnder($directory) as $relative) {
                if (isset($seen[$relative])) {
                    continue;
                }

                $target = $directory === 'tests' ? $relative : basename($relative);

                if ($pattern !== null && preg_match($pattern, $target) !== 1) {
                    continue;
                }

                $seen[$relative] = true;
                $this->consider($relative);
            }
        }

        usort($this->packed, static fn (array $a, array $b): int => $a['path'] <=> $b['path']);

        return ['packed' => $this->packed, 'skipped' => $this->skipped];
    }

    /**
     * Writes the zip of the planned files (plus PACKED_FILES.txt) and returns the engine that wrote it.
     *
     * @param  'auto'|'zip'|'phar'  $engine
     */
    public function write(string $out, string $engine = 'auto'): string
    {
        $entries = [];

        foreach ($this->packed as $file) {
            $entries[$file['path']] = (string) file_get_contents($this->root.'/'.$file['path']);
        }

        $manifest = "Files packed by tools/pack-lane-files.php (path, bytes, sha1):\n";

        foreach ($this->packed as $file) {
            $manifest .= sprintf("%s  %d  %s\n", $file['path'], $file['bytes'], sha1($entries[$file['path']]));
        }

        $entries['PACKED_FILES.txt'] = $manifest;

        if (is_file($out)) {
            unlink($out);
        }

        if (($engine === 'auto' || $engine === 'zip') && class_exists('ZipArchive')) {
            $zip = new ZipArchive;

            if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create '.$out);
            }

            foreach ($entries as $path => $content) {
                $zip->addFromString($path, $content);
            }

            if (! $zip->close()) {
                throw new RuntimeException('Could not finish writing '.$out);
            }

            return 'zip';
        }

        if ($engine === 'zip') {
            throw new RuntimeException('The zip extension is not available in this PHP.');
        }

        // Without ext-zip, PHP's own phar extension can still write a zip archive.
        $archive = new PharData($out, 0, null, Phar::ZIP);

        foreach ($entries as $path => $content) {
            $archive->addFromString($path, $content);
        }

        return 'phar';
    }

    private function consider(string $relative): void
    {
        $name = basename($relative);
        $path = $this->root.'/'.$relative;

        if (preg_match(self::SKIP_FILE_PATTERN, $name) === 1) {
            $this->skipped[] = ['path' => $relative, 'reason' => 'a file that may hold secrets or keys by its name'];

            return;
        }

        $bytes = (int) filesize($path);

        if ($bytes > self::MAX_FILE_BYTES) {
            $this->skipped[] = ['path' => $relative, 'reason' => 'larger than '.(int) (self::MAX_FILE_BYTES / 1000).' KB'];

            return;
        }

        $content = (string) file_get_contents($path);

        foreach (self::SECRET_PATTERNS as $what => $pattern) {
            if (preg_match($pattern, $content) === 1) {
                $this->skipped[] = ['path' => $relative, 'reason' => 'looks like it contains '.$what];

                return;
            }
        }

        $this->packed[] = ['path' => $relative, 'bytes' => $bytes];
    }

    /**
     * @return list<string>
     */
    private function phpFilesUnder(string $directory): array
    {
        $base = $this->root.'/'.$directory;

        if (! is_dir($base)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), self::SKIP_DIRECTORIES, true),
        ));
        $found = [];

        foreach ($iterator as $file) {
            if ($file->isFile() && ! $file->isLink() && str_ends_with($file->getFilename(), '.php')) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($this->root) + 1));
            }
        }

        sort($found);

        return $found;
    }

    public function totalBytes(): int
    {
        return array_sum(array_column($this->packed, 'bytes'));
    }

    public function limit(): int
    {
        return self::MAX_TOTAL_BYTES;
    }
}

$options = getopt('', ['root::', 'out::', 'list', 'engine::', 'help']);

if (isset($options['help'])) {
    echo "Usage: php tools/pack-lane-files.php [--out=FILE] [--list] [--root=DIR]\n";
    exit(0);
}

$root = isset($options['root']) && is_string($options['root']) ? rtrim(str_replace('\\', '/', $options['root']), '/') : str_replace('\\', '/', dirname(__DIR__));

if (! is_dir($root.'/app')) {
    fwrite(STDERR, "There is no app/ folder in $root: run this from the project root (or pass --root=DIR).\n");
    exit(2);
}

$packer = new LanePacker($root);
$plan = $packer->plan();

$byFolder = [];

foreach ($plan['packed'] as $file) {
    $parts = explode('/', $file['path']);
    $folder = count($parts) > 2 ? $parts[0].'/'.$parts[1] : $parts[0];
    $byFolder[$folder] = ($byFolder[$folder] ?? 0) + 1;
}

ksort($byFolder);

echo "Packing from $root\n\n";

foreach ($byFolder as $folder => $count) {
    echo sprintf("  %4d  %s\n", $count, $folder);
}

echo sprintf("\n  %4d  files, %s KB of source in total\n", count($plan['packed']), number_format($packer->totalBytes() / 1000, 0));

if ($plan['skipped'] !== []) {
    echo "\nSkipped (not packed):\n";

    foreach ($plan['skipped'] as $skip) {
        echo '  '.$skip['path'].'  — '.$skip['reason']."\n";
    }
}

if (isset($options['list'])) {
    echo "\nEvery file that would be packed:\n";

    foreach ($plan['packed'] as $file) {
        echo '  '.$file['path']."\n";
    }

    exit(0);
}

if ($plan['packed'] === []) {
    fwrite(STDERR, "\nNothing matched. Is this the project root?\n");
    exit(2);
}

if ($packer->totalBytes() > $packer->limit()) {
    fwrite(STDERR, "\nThe source is larger than ".number_format($packer->limit() / 1000000, 0)." MB; something unexpected is in app/. Nothing was written. Run with --list to see the files.\n");
    exit(2);
}

$out = isset($options['out']) && is_string($options['out']) ? str_replace('\\', '/', $options['out']) : $root.'/lane-files.zip';
$engine = isset($options['engine']) && is_string($options['engine']) ? $options['engine'] : 'auto';

if (! in_array($engine, ['auto', 'zip', 'phar'], true)) {
    fwrite(STDERR, "--engine must be auto, zip or phar.\n");
    exit(2);
}

$used = $packer->write($out, $engine);

echo "\nWritten: $out  (".number_format((int) filesize($out) / 1000, 0)." KB, $used)\n";
echo "It holds PACKED_FILES.txt, the list of everything inside. Read it, then upload this one file.\n";
