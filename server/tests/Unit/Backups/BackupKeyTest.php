<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Services\Backups\BackupKeySource;
use App\Support\Backups\BackupKey;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The backups' own key (docs/design.md OPS-30, SEC-4, SEC-64): read from its environment form, refused
 * plainly when missing or malformed without repeating what was given, and never shown by a dump or
 * serialized.
 */
final class BackupKeyTest extends TestCase
{
    public function test_the_environment_form_gives_its_version_and_a_derived_stream_key(): void
    {
        $hex = bin2hex(random_bytes(32));
        $key = BackupKey::fromText("7:{$hex}");

        $this->assertSame(7, $key->version);
        $this->assertSame(32, strlen($key->streamKey()));
        $this->assertNotSame(hex2bin($hex), $key->streamKey(), 'The stream is encrypted under a derived key, never the key itself.');
        $this->assertSame($key->streamKey(), BackupKey::fromText("7:{$hex}")->streamKey());
    }

    public function test_the_bytes_are_in_no_dump_and_never_serialized(): void
    {
        $hex = bin2hex(random_bytes(32));
        $key = BackupKey::fromText("1:{$hex}");

        $this->assertStringNotContainsString($hex, print_r($key, true));
        $this->assertStringNotContainsString((string) hex2bin($hex), var_export($key, true));
        $this->expectException(\LogicException::class);
        serialize($key);
    }

    public function test_a_missing_or_malformed_key_is_refused_without_repeating_it(): void
    {
        $missing = (new BackupKeySource(null))->key();
        $blank = (new BackupKeySource('  '))->key();
        $malformed = (new BackupKeySource('1:not-hex-secretish'))->key();

        $this->assertInstanceOf(Refusal::class, $missing);
        $this->assertSame([RefusalCode::Unavailable, 'MH_BACKUP_KEY is not set, so no backup can be encrypted or read.'], [$missing->code, $missing->message]);
        $this->assertInstanceOf(Refusal::class, $blank);
        $this->assertInstanceOf(Refusal::class, $malformed);
        $this->assertStringNotContainsString('secretish', $malformed->message.$malformed->devMessage);
        $this->assertInstanceOf(BackupKey::class, (new BackupKeySource('2:'.bin2hex(random_bytes(32))))->key());
    }
}
