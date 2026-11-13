<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKey;
use App\Support\Backups\EncryptedBackupFile;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\EncryptedBackupWriter;
use PHPUnit\Framework\TestCase;

/**
 * The encrypted backup file (docs/design.md OPS-3, OPS-30): what is written a part at a time reads back
 * whole with the same key, the plain bytes are nowhere in the file, and each way the file can be wrong
 * is refused with its own plain reason.
 */
final class EncryptedBackupFileTest extends TestCase
{
    public function test_bytes_written_in_any_pieces_read_back_whole_across_many_parts(): void
    {
        $key = $this->key(1);
        $plain = random_bytes(EncryptedBackupFile::PART_BYTES * 2 + 123).'PGDMP'.str_repeat('readable text ', 100);
        $path = $this->path();
        $writer = new EncryptedBackupWriter($path, $key);
        foreach (str_split($plain, 7001) as $piece) {
            $writer->write($piece);
        }
        $written = $writer->finish();

        $this->assertSame(['sizeBytes' => filesize($path), 'sha256' => hash_file('sha256', $path)], $written);
        $this->assertStringNotContainsString('readable text', (string) file_get_contents($path));
        $this->assertSame($plain, $this->readAll($path, $key));
    }

    public function test_an_empty_backup_reads_back_empty(): void
    {
        $key = $this->key(1);
        $path = $this->path();
        (new EncryptedBackupWriter($path, $key))->finish();

        $this->assertSame('', $this->readAll($path, $key));
    }

    public function test_another_key_of_the_same_version_does_not_decrypt(): void
    {
        $path = $this->written(random_bytes(100), $this->key(1));

        $this->assertFailure('The backup does not decrypt with MH_BACKUP_KEY: the key is not the one it was made with, or the file was changed.', $path, $this->key(1));
    }

    public function test_another_version_of_the_key_is_named(): void
    {
        $path = $this->written(random_bytes(100), $this->key(3));

        $this->assertFailure('The backup was made with version 3 of the backup key, and MH_BACKUP_KEY here is version 4.', $path, $this->key(4));
    }

    public function test_a_part_changed_after_the_first_shows(): void
    {
        $key = $this->key(1);
        $path = $this->written(random_bytes(EncryptedBackupFile::PART_BYTES * 2), $key);
        $bytes = (string) file_get_contents($path);
        $at = strlen($bytes) - 40;
        file_put_contents($path, substr($bytes, 0, $at).chr(ord($bytes[$at]) ^ 0x80).substr($bytes, $at + 1));

        $this->assertFailure('The backup file was changed after it was made: a part of it does not decrypt.', $path, $key);
    }

    public function test_a_file_cut_short_or_running_on_shows(): void
    {
        $key = $this->key(1);
        $plain = random_bytes(EncryptedBackupFile::PART_BYTES + 10);
        $path = $this->written($plain, $key);
        $bytes = (string) file_get_contents($path);
        $wholeParts = EncryptedBackupFile::HEADER_BYTES + 4 + EncryptedBackupFile::PART_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

        file_put_contents($path, substr($bytes, 0, $wholeParts));
        $this->assertFailure('The backup file ends before its last part: it was cut short.', $path, $key);
        file_put_contents($path, substr($bytes, 0, -5));
        $this->assertFailure('The backup file ends inside a part: it was cut short.', $path, $key);
        file_put_contents($path, $bytes.'more');
        $this->assertFailure('The backup file carries bytes after its last part: it was changed.', $path, $key);
    }

    public function test_a_file_that_is_not_a_backup_is_refused(): void
    {
        $path = $this->path();
        file_put_contents($path, 'PGDMP and nothing else of ours');

        $this->assertFailure('The file is not an encrypted backup of this system.', $path, $this->key(1));
    }

    /**
     * A key of a version, with bytes of its own.
     *
     * @param  int  $version  Its version.
     */
    private function key(int $version): BackupKey
    {
        return new BackupKey($version, random_bytes(BackupKey::BYTES));
    }

    /**
     * A path in the run's temporary folder that does not exist yet.
     */
    private function path(): string
    {
        return sys_get_temp_dir().'/encryptedBackup-'.bin2hex(random_bytes(6));
    }

    /**
     * An encrypted file of some bytes.
     *
     * @param  string  $plain  The bytes.
     * @param  BackupKey  $key  The key.
     */
    private function written(string $plain, BackupKey $key): string
    {
        $path = $this->path();
        $writer = new EncryptedBackupWriter($path, $key);
        $writer->write($plain);
        $writer->finish();

        return $path;
    }

    /**
     * Everything a file decrypts to.
     *
     * @param  string  $path  The file.
     * @param  BackupKey  $key  The key.
     */
    private function readAll(string $path, BackupKey $key): string
    {
        $reader = new EncryptedBackupReader($path, $key);
        $plain = '';
        while (($part = $reader->next()) !== null) {
            $plain .= $part;
        }

        return $plain;
    }

    /**
     * Reading a file through fails with a message.
     *
     * @param  string  $message  The message.
     * @param  string  $path  The file.
     * @param  BackupKey  $key  The key.
     */
    private function assertFailure(string $message, string $path, BackupKey $key): void
    {
        try {
            $this->readAll($path, $key);
            $this->fail('The file read through.');
        } catch (BackupFailure $failure) {
            $this->assertSame($message, $failure->getMessage());
        }
    }
}
