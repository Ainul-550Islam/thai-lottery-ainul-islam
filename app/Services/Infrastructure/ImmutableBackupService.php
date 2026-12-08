<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Support\Backup\BackupCipher;
use RuntimeException;

class ImmutableBackupService
{
    private const CIPHER = 'aes-256-cbc';

    private ?BackupCipher $fileCipher = null;

    public function __construct(
        private readonly ?string $backupKey = null
    ) {}

    /**
     * Encrypt raw database dump data using AES-256-CBC with SHA-256 fingerprint.
     *
     * @return array{encrypted_payload: string, sha256_fingerprint: string, iv_hex: string}
     */
    public function encryptDumpData(string $rawDumpSql): array
    {
        $derivedKey = hash('sha256', $this->key(), true);

        $iv = random_bytes(16);

        $encrypted = openssl_encrypt(
            $rawDumpSql,
            self::CIPHER,
            $derivedKey,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($encrypted === false) {
            throw new RuntimeException('Failed to encrypt database dump.');
        }

        $fullPayload = $iv.$encrypted;
        $sha256 = hash('sha256', $fullPayload);

        return [
            'encrypted_payload' => base64_encode($fullPayload),
            'sha256_fingerprint' => $sha256,
            'iv_hex' => bin2hex($iv),
        ];
    }

    /**
     * Decrypt encrypted backup archive using private secret key.
     */
    public function decryptDumpData(string $base64Payload): string
    {
        $raw = base64_decode($base64Payload, true);
        if ($raw === false || strlen($raw) <= 16) {
            throw new RuntimeException('Invalid encrypted backup structure.');
        }

        $iv = substr($raw, 0, 16);
        $cipherText = substr($raw, 16);

        $derivedKey = hash('sha256', $this->key(), true);

        $decrypted = openssl_decrypt(
            $cipherText,
            self::CIPHER,
            $derivedKey,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($decrypted === false) {
            throw new RuntimeException('Backup decryption failed (corrupted or wrong key).');
        }

        return $decrypted;
    }

    private function key(): string
    {
        $key = $this->backupKey ?? config('app.backup_encryption_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('Backup encryption is not configured: set BACKUP_ENCRYPTION_KEY.');
        }

        return $key;
    }

    /**
     * Encrypt a file into a TL backup envelope.
     *
     * The plaintext goes in, an authenticated envelope comes out. The MAC is
     * written last, so a half-written archive fails verification instead of
     * decrypting to a truncated dump; on failure BackupCipher removes the partial
     * destination and throws a RuntimeException.
     *
     * @return array{sha256: string, bytes: int, ciphertext_bytes: int}
     */
    public function encryptFile(string $sourcePath, string $destinationPath): array
    {
        return $this->fileCipher()->encryptFile($sourcePath, $destinationPath);
    }

    /**
     * Authenticate and decrypt a TL backup file envelope.
     *
     * The file format and its HMAC live in BackupCipher; this is the entry point
     * the backup commands use, so they depend on one service. The archive is
     * authenticated BEFORE any plaintext is written, and a failure removes the
     * partial destination and throws a RuntimeException (wrong key, tampering,
     * truncation or an unsupported format).
     *
     * @param  string|null  $expectedSha256  when given, the archive on disk must match it
     * @return array{bytes: int, chunks: int}
     */
    public function decryptFile(string $sourcePath, string $destinationPath, ?string $expectedSha256 = null): array
    {
        return $this->fileCipher()->decryptFile($sourcePath, $destinationPath, $expectedSha256);
    }

    /**
     * Read an archive's envelope header without decrypting anything.
     *
     * @return array{magic: string, version: int, plaintext_ready: bool}
     */
    public function inspectFile(string $path): array
    {
        return $this->fileCipher()->inspectFile($path);
    }

    /**
     * The file cipher is built on first use, so a missing or placeholder key
     * surfaces as a RuntimeException at the call that needs it. Building it in
     * the constructor would break the string methods above on deployments that
     * only configure the older app.backup_encryption_key.
     */
    private function fileCipher(): BackupCipher
    {
        return $this->fileCipher ??= new BackupCipher($this->backupKey);
    }
}
