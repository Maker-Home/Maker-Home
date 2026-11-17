<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Enums\Integrations\BackupType;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKey;
use App\Support\Backups\BackupKeys;
use App\Support\Backups\EncryptedBackupFile;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\EncryptedBackupWriter;
use PHPUnit\Framework\TestCase;

/**
 * The encrypted backup file (docs/design.md OPS-3, OPS-30, SEC-64): what is written a part at a time
 * reads back whole with the key of its version, the plain bytes are nowhere in the file, what it holds
 * and when it was made are sealed in its header, and each way the file can be wrong is refused with its
 * own plain reason, a part swapped, removed or repeated among them.
 */
final class EncryptedBackupFileTest extends TestCase
{
    public function test_bytes_written_in_any_pieces_read_back_whole_across_many_parts(): void
    {
        $key = $this->key(1);
        $plain = random_bytes(EncryptedBackupFile::PART_BYTES * 2 + 123).'PGDMP'.str_repeat('readable text ', 100);
        $path = $this->path();
        $writer = new EncryptedBackupWriter($path, $key, BackupType::Database, $this->moment());
        foreach (str_split($plain, 7001) as $piece) {
            $writer->write($piece);
        }
        $written = $writer->finish();

        $this->assertSame(['sizeBytes' => filesize($path), 'sha256' => hash_file('sha256', $path)], $written);
        $this->assertStringNotContainsString('readable text', (string) file_get_contents($path));
        $this->assertSame($plain, $this->readAll($path, new BackupKeys($key)));
    }

    public function test_an_empty_backup_reads_back_empty(): void
    {
        $key = $this->key(1);
        $path = $this->path();
        (new EncryptedBackupWriter($path, $key, BackupType::AuditTrail, $this->moment()))->finish();

        $this->assertSame('', $this->readAll($path, new BackupKeys($key)));
    }

    public function test_what_it_holds_and_when_it_was_made_are_read_from_its_sealed_header(): void
    {
        $key = $this->key(2);
        $madeAt = $this->moment();
        $path = $this->path();
        $writer = new EncryptedBackupWriter($path, $key, BackupType::AuditTrail, $madeAt);
        $writer->write('{"sequence":1}'."\n");
        $writer->finish();

        $reader = new EncryptedBackupReader($path, new BackupKeys($key));

        $this->assertSame([BackupType::AuditTrail, $madeAt->format('U.u'), 2], [$reader->type, $reader->madeAt->format('U.u'), $reader->keyVersion]);
        $this->assertSame('UTC', $reader->madeAt->getTimezone()->getName());
        $this->assertFailure('The backup holds the audit trail, not the database.', $path, new BackupKeys($key), BackupType::Database);
    }

    public function test_the_version_of_the_code_that_made_it_is_sealed_in_its_header(): void
    {
        $key = $this->key(1);
        $commit = bin2hex(random_bytes(20));
        $path = $this->path();
        $writer = new EncryptedBackupWriter($path, $key, BackupType::Database, $this->moment(), $commit);
        $writer->write('PGDMP');
        $writer->finish();
        $bytes = (string) file_get_contents($path);

        $this->assertSame($commit, (new EncryptedBackupReader($path, new BackupKeys($key)))->codeVersion);
        $this->assertNull((new EncryptedBackupReader($this->written('PGDMP', $key), new BackupKeys($key)))->codeVersion, 'A backup made where the version is not known says so.');
        file_put_contents($path, substr_replace($bytes, chr(ord($bytes[EncryptedBackupFile::CODE_VERSION_AT]) ^ 1), EncryptedBackupFile::CODE_VERSION_AT, 1));
        $this->assertFailure('The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.', $path, new BackupKeys($key));
    }

    public function test_a_backup_of_the_form_before_the_code_version_reads_as_one_whose_version_is_not_known(): void
    {
        $key = $this->key(1);
        $madeAt = $this->moment();
        $microseconds = (int) $madeAt->format('U') * 1000000 + (int) $madeAt->format('u');
        [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key->streamKey());
        $header = EncryptedBackupFile::MAGIC.chr(EncryptedBackupFile::FORMAT_WITHOUT_CODE_VERSION).pack('N', 1).chr(EncryptedBackupFile::typeByte(BackupType::Database)).pack('J', $microseconds).$streamHeader;
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($state, 'PGDMP of the second form', $header, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $path = $this->path();
        file_put_contents($path, $header.pack('N', strlen($sealed)).$sealed);

        $reader = new EncryptedBackupReader($path, new BackupKeys($key));

        $this->assertSame([BackupType::Database, null, $madeAt->format('U.u')], [$reader->type, $reader->codeVersion, $reader->madeAt->format('U.u')]);
        $this->assertSame('PGDMP of the second form', $this->readAll($path, new BackupKeys($key)));
    }

    public function test_a_header_changed_to_say_another_type_or_time_does_not_decrypt(): void
    {
        $key = $this->key(1);
        $path = $this->written(random_bytes(100), $key);
        $bytes = (string) file_get_contents($path);

        file_put_contents($path, substr_replace($bytes, chr(EncryptedBackupFile::typeByte(BackupType::AuditTrail)), 9, 1));
        $this->assertFailure('The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.', $path, new BackupKeys($key));
        file_put_contents($path, substr_replace($bytes, chr(ord($bytes[17]) ^ 1), 17, 1));
        $this->assertFailure('The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.', $path, new BackupKeys($key));
    }

    public function test_another_key_of_the_same_version_does_not_decrypt(): void
    {
        $path = $this->written(random_bytes(100), $this->key(1));

        $this->assertFailure('The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.', $path, new BackupKeys($this->key(1)));
    }

    public function test_a_backup_made_with_a_retired_key_is_read_with_that_key_and_one_not_held_is_named(): void
    {
        $retired = $this->key(3);
        $current = $this->key(4);
        $plain = random_bytes(500);
        $path = $this->written($plain, $retired);

        $this->assertSame($plain, $this->readAll($path, new BackupKeys($current, [$retired])));
        $this->assertFailure('The backup was created with version 3 of the backup key, which neither MH_BACKUP_KEY (version 4) nor MH_BACKUP_KEY_PREVIOUS holds here.', $path, new BackupKeys($current));
    }

    public function test_a_retired_key_of_the_current_version_is_refused(): void
    {
        $this->expectExceptionMessage('MH_BACKUP_KEY_PREVIOUS holds a key of version 2, the version of MH_BACKUP_KEY: a replacement key takes a new version.');

        new BackupKeys($this->key(2), [$this->key(2)]);
    }

    public function test_a_part_changed_after_the_first_shows(): void
    {
        $key = $this->key(1);
        $path = $this->written(random_bytes(EncryptedBackupFile::PART_BYTES * 2), $key);
        $bytes = (string) file_get_contents($path);
        $at = strlen($bytes) - 40;
        file_put_contents($path, substr($bytes, 0, $at).chr(ord($bytes[$at]) ^ 0x80).substr($bytes, $at + 1));

        $this->assertFailure('The backup file was changed after it was created: a part of it does not decrypt.', $path, new BackupKeys($key));
    }

    public function test_two_parts_swapped_a_middle_part_removed_or_the_last_part_repeated_shows(): void
    {
        $key = $this->key(1);
        $path = $this->written(random_bytes(EncryptedBackupFile::PART_BYTES * 3 + 10), $key);
        [$header, $parts] = $this->parts((string) file_get_contents($path));
        $this->assertCount(4, $parts);
        $changed = 'The backup file was changed after it was created: a part of it does not decrypt.';

        file_put_contents($path, $header.$parts[0].$parts[2].$parts[1].$parts[3]);
        $this->assertFailure($changed, $path, new BackupKeys($key));
        file_put_contents($path, $header.$parts[0].$parts[2].$parts[3]);
        $this->assertFailure($changed, $path, new BackupKeys($key));
        file_put_contents($path, $header.$parts[0].$parts[1].$parts[2].$parts[3].$parts[3]);
        $this->assertFailure('The backup file carries bytes after its last part: it was changed.', $path, new BackupKeys($key));
        file_put_contents($path, $header.$parts[1].$parts[0].$parts[2].$parts[3]);
        $this->assertFailure('The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.', $path, new BackupKeys($key));
    }

    public function test_a_file_cut_short_or_running_on_shows(): void
    {
        $key = $this->key(1);
        $plain = random_bytes(EncryptedBackupFile::PART_BYTES + 10);
        $path = $this->written($plain, $key);
        $bytes = (string) file_get_contents($path);
        $wholeParts = EncryptedBackupFile::HEADER_BYTES + 4 + EncryptedBackupFile::PART_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

        file_put_contents($path, substr($bytes, 0, $wholeParts));
        $this->assertFailure('The backup file ends before its last part: it was cut short.', $path, new BackupKeys($key));
        file_put_contents($path, substr($bytes, 0, -5));
        $this->assertFailure('The backup file ends inside a part: it was cut short.', $path, new BackupKeys($key));
        file_put_contents($path, $bytes.'more');
        $this->assertFailure('The backup file carries bytes after its last part: it was changed.', $path, new BackupKeys($key));
    }

    public function test_a_file_that_is_not_a_backup_or_of_the_first_form_is_refused(): void
    {
        $path = $this->path();
        file_put_contents($path, 'PGDMP and nothing else of ours, long enough to fill a header and then some more bytes');
        $this->assertFailure('The file is not an encrypted backup of this system.', $path, new BackupKeys($this->key(1)));

        $bytes = (string) file_get_contents($this->written(random_bytes(10), $this->key(1)));
        file_put_contents($path, substr_replace($bytes, chr(1), 4, 1));
        $this->assertFailure('The backup is in a form of the backup file that this system does not read: it does not say under its seal what it holds or when it was created.', $path, new BackupKeys($this->key(1)));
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
     * A moment to make a backup at: now, to the microsecond.
     */
    private function moment(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * A path in the run's temporary folder that does not exist yet.
     */
    private function path(): string
    {
        return sys_get_temp_dir().'/encryptedBackup-'.bin2hex(random_bytes(6));
    }

    /**
     * An encrypted backup of the database of some bytes.
     *
     * @param  string  $plain  The bytes.
     * @param  BackupKey  $key  The key.
     */
    private function written(string $plain, BackupKey $key): string
    {
        $path = $this->path();
        $writer = new EncryptedBackupWriter($path, $key, BackupType::Database, $this->moment());
        $writer->write($plain);
        $writer->finish();

        return $path;
    }

    /**
     * A file's header and its parts, each with its length in front, as written.
     *
     * @param  string  $bytes  The file.
     * @return array{0: string, 1: list<string>}
     */
    private function parts(string $bytes): array
    {
        $header = substr($bytes, 0, EncryptedBackupFile::HEADER_BYTES);
        $parts = [];
        for ($at = EncryptedBackupFile::HEADER_BYTES; $at < strlen($bytes);) {
            $length = unpack('N', substr($bytes, $at, 4));
            $this->assertIsArray($length);
            $this->assertIsInt($length[1]);
            $parts[] = substr($bytes, $at, 4 + $length[1]);
            $at += 4 + $length[1];
        }

        return [$header, $parts];
    }

    /**
     * Everything a file decrypts to.
     *
     * @param  string  $path  The file.
     * @param  BackupKeys  $keys  The keys.
     * @param  ?BackupType  $expected  What it must hold.
     */
    private function readAll(string $path, BackupKeys $keys, ?BackupType $expected = null): string
    {
        $reader = new EncryptedBackupReader($path, $keys, $expected);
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
     * @param  BackupKeys  $keys  The keys.
     * @param  ?BackupType  $expected  What it must hold.
     */
    private function assertFailure(string $message, string $path, BackupKeys $keys, ?BackupType $expected = null): void
    {
        try {
            $this->readAll($path, $keys, $expected);
            $this->fail('The file read through.');
        } catch (BackupFailure $failure) {
            $this->assertSame($message, $failure->getMessage());
        }
    }
}
