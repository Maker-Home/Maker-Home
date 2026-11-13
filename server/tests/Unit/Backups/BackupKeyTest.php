<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Services\Backups\BackupKeySource;
use App\Support\Backups\BackupKey;
use App\Support\Backups\BackupKeyRules;
use App\Support\Backups\BackupKeys;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The backups' own keys (docs/design.md OPS-30, SEC-4, SEC-64): read from their environment form, the
 * retired ones beside the current one, refused plainly when missing or malformed without repeating what
 * was given, never shown by a dump or serialized; and the keys a server does not start with.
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

    public function test_the_retired_keys_are_held_beside_the_current_one_by_version(): void
    {
        $current = '5:'.bin2hex(random_bytes(32));
        $retired = ['3:'.bin2hex(random_bytes(32)), '4:'.bin2hex(random_bytes(32))];

        $keys = (new BackupKeySource($current, ' '.implode(' , ', $retired).' ,'))->keys();
        $wrong = (new BackupKeySource($current, '4:not-a-key-secretish'))->keys();
        $sameVersion = (new BackupKeySource($current, '5:'.bin2hex(random_bytes(32))))->keys();

        $this->assertInstanceOf(BackupKeys::class, $keys);
        $this->assertSame([5, 5, 3, 4, null], [$keys->current->version, $keys->forVersion(5)?->version, $keys->forVersion(3)?->version, $keys->forVersion(4)?->version, $keys->forVersion(2)]);
        $this->assertSame(BackupKey::fromText($retired[0])->streamKey(), $keys->forVersion(3)?->streamKey());
        $this->assertInstanceOf(Refusal::class, $wrong);
        $this->assertStringNotContainsString('secretish', $wrong->message.$wrong->devMessage);
        $this->assertInstanceOf(Refusal::class, $sameVersion);
        $this->assertStringContainsString('the version of MH_BACKUP_KEY', $sameVersion->message);
        $this->assertStringNotContainsString(substr($current, 2), print_r($keys, true));
    }

    public function test_outside_development_the_server_does_not_start_without_a_backup_key_of_its_own(): void
    {
        $master = '1:'.bin2hex(random_bytes(32));
        $own = '1:'.bin2hex(random_bytes(32));
        $development = '1:fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210';

        $this->assertStringStartsWith('MH_BACKUP_KEY is not set', (string) BackupKeyRules::problemAtStart(false, null, null, $master, null));
        $this->assertStringStartsWith('MH_BACKUP_KEY is not set', (string) BackupKeyRules::problemAtStart(false, ' ', null, $master, null));
        $this->assertStringStartsWith('MH_BACKUP_KEY is the development key', (string) BackupKeyRules::problemAtStart(false, $development, null, $master, null));
        $this->assertStringStartsWith('MH_BACKUP_KEY is written', (string) BackupKeyRules::problemAtStart(false, 'not a key', null, $master, null));
        $this->assertNull(BackupKeyRules::problemAtStart(false, $own, null, $master, null));
        $this->assertNull(BackupKeyRules::problemAtStart(true, null, null, $master, null), 'In development a process starts without one, and makes no backup.');
        $this->assertNull(BackupKeyRules::problemAtStart(true, $development, null, $master, null));
    }

    public function test_no_backup_key_may_be_a_master_key_and_no_retired_key_may_share_the_current_version(): void
    {
        $masterHex = bin2hex(random_bytes(32));
        $retiredMasterHex = bin2hex(random_bytes(32));
        $own = '2:'.bin2hex(random_bytes(32));

        $sameAsMaster = BackupKeyRules::problemAtStart(true, '7:'.strtoupper($masterHex), null, "3:{$masterHex}", null);
        $sameAsRetiredMaster = BackupKeyRules::problemAtStart(false, $own, '1:'.$retiredMasterHex, "3:{$masterHex}", "2:{$retiredMasterHex}");
        $sameVersion = BackupKeyRules::problemAtStart(true, $own, '2:'.bin2hex(random_bytes(32)), "3:{$masterHex}", null);

        $this->assertSame('A backup key (version 7) is the master key (version 3): the backups have a key of their own, so a backup alone is not the whole system.', $sameAsMaster);
        $this->assertSame('A backup key (version 1) is the master key (version 2): the backups have a key of their own, so a backup alone is not the whole system.', $sameAsRetiredMaster);
        $this->assertStringContainsString('the version of MH_BACKUP_KEY', (string) $sameVersion);
        foreach ([$sameAsMaster, $sameAsRetiredMaster, $sameVersion] as $problem) {
            $this->assertStringNotContainsString($masterHex, (string) $problem);
        }
    }

    public function test_the_development_key_fingerprint_is_the_one_compose_override_commits(): void
    {
        $override = (string) file_get_contents(dirname(__DIR__, 4).'/compose.override.yml');
        if (preg_match('/MH_BACKUP_KEY: "([^"]+)"/', $override, $found) !== 1) {
            $this->fail('compose.override.yml commits no MH_BACKUP_KEY.');
        }

        $this->assertSame(BackupKeyRules::DEVELOPMENT_KEY_FINGERPRINT, hash('sha256', $found[1]));
    }
}
