<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Secrets;

use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The keyring: a value encrypted for a purpose comes back as it went, under the master key of its version or a
 * retired one, and no key's bytes are shown, serialized or exported (SEC-4, SEC-64).
 */
final class KeyringTest extends TestCase
{
    public function test_a_value_comes_back_as_it_went(): void
    {
        $keyring = $this->keyring();
        $purpose = new KeyPurpose('settings', 1);

        $this->assertSame('plugin secret', $keyring->decrypt($purpose, $keyring->encrypt($purpose, 'plugin secret')));
        $this->assertSame('', $keyring->decrypt($purpose, $keyring->encrypt($purpose, '')));
    }

    public function test_the_stored_form_names_both_versions(): void
    {
        $stored = $this->keyring()->encrypt(new KeyPurpose('settings', 3), 'value');

        $this->assertStringStartsWith('{enc:1.3}', $stored);
        $this->assertTrue($this->keyring()->isEncrypted($stored));
        $this->assertFalse($this->keyring()->isEncrypted('value'));
        $this->assertStringNotContainsString('value', $stored);
    }

    public function test_the_same_value_is_stored_differently_each_time(): void
    {
        $keyring = $this->keyring();
        $purpose = new KeyPurpose('settings', 1);

        $this->assertNotSame($keyring->encrypt($purpose, 'same'), $keyring->encrypt($purpose, 'same'));
    }

    public function test_a_value_does_not_decrypt_for_another_purpose(): void
    {
        $keyring = $this->keyring();
        $stored = $keyring->encrypt(new KeyPurpose('settings', 1), 'value');

        $this->expectException(\RuntimeException::class);
        $keyring->decrypt(new KeyPurpose('pluginState', 1), $stored);
    }

    public function test_a_damaged_value_does_not_decrypt(): void
    {
        $keyring = $this->keyring();
        $purpose = new KeyPurpose('settings', 1);
        $stored = $keyring->encrypt($purpose, 'value');
        $damaged = substr($stored, 0, -2).(substr($stored, -2, 1) === 'A' ? 'B' : 'A').substr($stored, -1);

        $this->expectException(\RuntimeException::class);
        $keyring->decrypt($purpose, $damaged);
    }

    public function test_a_value_not_in_the_stored_form_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not in the encrypted form');

        $this->keyring()->decrypt(new KeyPurpose('settings', 1), 'plain text');
    }

    public function test_an_older_purpose_version_still_decrypts_and_asks_to_be_encrypted_again(): void
    {
        $keyring = $this->keyring();
        $stored = $keyring->encrypt(new KeyPurpose('settings', 1), 'value');
        $raised = new KeyPurpose('settings', 2);

        $this->assertSame('value', $keyring->decrypt($raised, $stored));
        $this->assertTrue($keyring->needsReencryption($raised, $stored));
        $this->assertFalse($keyring->needsReencryption($raised, $keyring->encrypt($raised, 'value')));
    }

    public function test_a_retired_master_key_decrypts_what_it_made(): void
    {
        $purpose = new KeyPurpose('settings', 1);
        $old = MasterKey::fromText('1:'.str_repeat('aa', 32));
        $new = MasterKey::fromText('2:'.str_repeat('bb', 32));
        $stored = (new Keyring($old, [], new FixedRandomSource))->encrypt($purpose, 'value');

        $replaced = new Keyring($new, [$old], new FixedRandomSource);

        $this->assertSame('value', $replaced->decrypt($purpose, $stored));
        $this->assertTrue($replaced->needsReencryption($purpose, $stored));
        $this->assertStringStartsWith('{enc:2.1}', $replaced->encrypt($purpose, 'value'));
    }

    public function test_a_value_under_a_master_key_no_longer_held_is_an_error(): void
    {
        $purpose = new KeyPurpose('settings', 1);
        $stored = (new Keyring(MasterKey::fromText('1:'.str_repeat('aa', 32)), [], new FixedRandomSource))->encrypt($purpose, 'value');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('version 1');
        (new Keyring(MasterKey::fromText('2:'.str_repeat('bb', 32)), [], new FixedRandomSource))->decrypt($purpose, $stored);
    }

    public function test_it_says_which_master_key_is_in_use_and_which_retired_ones_it_holds(): void
    {
        $alone = new Keyring(MasterKey::fromText('3:'.str_repeat('aa', 32)), [], new FixedRandomSource);
        $replacing = new Keyring(MasterKey::fromText('3:'.str_repeat('aa', 32)), [MasterKey::fromText('2:'.str_repeat('bb', 32)), MasterKey::fromText('1:'.str_repeat('cc', 32))], new FixedRandomSource);

        $this->assertSame(3, $alone->currentMasterVersion());
        $this->assertSame([], $alone->retiredMasterVersions());
        $this->assertSame(3, $replacing->currentMasterVersion());
        $this->assertSame([1, 2], $replacing->retiredMasterVersions());
    }

    public function test_two_keys_of_one_version_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Keyring(MasterKey::fromText('1:'.str_repeat('aa', 32)), [MasterKey::fromText('1:'.str_repeat('bb', 32))], new FixedRandomSource);
    }

    public function test_the_keyring_is_made_from_the_environments_text(): void
    {
        $keyring = Keyring::fromText('2:'.str_repeat('bb', 32), '1:'.str_repeat('aa', 32).', ', new FixedRandomSource);
        $purpose = new KeyPurpose('settings', 1);
        $stored = (new Keyring(MasterKey::fromText('1:'.str_repeat('aa', 32)), [], new FixedRandomSource))->encrypt($purpose, 'value');

        $this->assertSame(2, $keyring->currentMasterVersion());
        $this->assertSame('value', $keyring->decrypt($purpose, $stored));
    }

    public function test_with_no_master_key_the_keyring_refuses_to_exist(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MH_ENCRYPTION_KEY');

        Keyring::fromText(null, null, new FixedRandomSource);
    }

    public function test_a_derived_key_is_the_purposes_own(): void
    {
        $keyring = $this->keyring();
        $badge = new KeyPurpose('badgeSignature', 2);

        $this->assertSame(32, strlen($keyring->derivedKey($badge)));
        $this->assertSame($keyring->derivedKey($badge), $keyring->derivedKey($badge, 2));
        $this->assertNotSame($keyring->derivedKey($badge), $keyring->derivedKey($badge, 1));
        $this->assertNotSame($keyring->derivedKey($badge), $keyring->derivedKey(new KeyPurpose('settings', 2)));
    }

    public function test_a_dump_shows_no_key_bytes(): void
    {
        $dumped = print_r($this->keyring(), true);

        $this->assertStringNotContainsString(str_repeat('ab', 4), $dumped);
        $this->assertStringNotContainsString(str_repeat("\xab", 4), $dumped);
    }

    /**
     * A keyring over one master key of version 1.
     */
    private function keyring(): Keyring
    {
        return new Keyring(MasterKey::fromText('1:'.str_repeat('ab', 32)), [], new FixedRandomSource);
    }

    public function test_a_keyring_is_never_serialized(): void
    {
        $keyring = Keyring::fromText('1:'.str_repeat('11', 32), null, new FixedRandomSource);

        $this->expectException(\LogicException::class);
        serialize($keyring);
    }

    public function test_an_exported_keyring_holds_no_key_bytes(): void
    {
        $keyring = Keyring::fromText('1:'.str_repeat('1d', 32), '2:'.str_repeat('c7', 32), new FixedRandomSource);

        $exported = var_export($keyring, true);

        $this->assertStringContainsString('MasterKey', $exported, 'The export did not reach the keys; this test proves nothing.');
        foreach (["\x1d", "\xc7"] as $byte) {
            $this->assertStringNotContainsString(str_repeat($byte, 4), $exported);
            $this->assertStringNotContainsString(str_repeat(bin2hex($byte), 4), $exported);
        }
    }
}
