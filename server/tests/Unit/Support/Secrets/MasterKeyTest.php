<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Secrets;

use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\MasterKey;
use App\Support\Secrets\MasterKeyGenerator;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * A master key read from its environment form, refused when malformed without repeating it, deriving a key for
 * each purpose and version, and never shown in a dump (SEC-4).
 */
final class MasterKeyTest extends TestCase
{
    public function test_a_key_is_read_from_its_environment_form(): void
    {
        $text = '3:'.str_repeat('ab', 32);
        $key = MasterKey::fromText($text);

        $this->assertSame(3, $key->version);
        $this->assertSame($text, $key->toText());
    }

    public function test_upper_case_hex_is_read(): void
    {
        $this->assertSame('1:'.str_repeat('ab', 32), MasterKey::fromText('1:'.str_repeat('AB', 32))->toText());
    }

    public function test_a_malformed_key_is_refused_without_repeating_it(): void
    {
        foreach (['', str_repeat('ab', 32), '0:'.str_repeat('ab', 32), '1:'.str_repeat('ab', 31), '1:'.str_repeat('zz', 32)] as $text) {
            try {
                MasterKey::fromText($text);
                $this->fail('A malformed key was accepted.');
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringNotContainsString(str_repeat('ab', 8), $refused->getMessage());
            }
        }
    }

    public function test_a_key_must_be_thirty_two_bytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MasterKey(1, str_repeat('k', 31));
    }

    public function test_a_dump_shows_the_version_and_never_the_bytes(): void
    {
        $dumped = print_r(MasterKey::fromText('2:'.str_repeat('cd', 32)), true);

        $this->assertStringContainsString('2', $dumped);
        $this->assertStringNotContainsString(str_repeat('cd', 4), $dumped);
        $this->assertStringNotContainsString(str_repeat("\xcd", 4), $dumped);
    }

    public function test_each_purpose_and_version_derives_its_own_key(): void
    {
        $key = MasterKey::fromText('1:'.str_repeat('ab', 32));
        $settings = new KeyPurpose('settings', 1);
        $badge = new KeyPurpose('badgeSignature', 1);

        $this->assertSame(32, strlen($key->derive($settings->context(1))));
        $this->assertNotSame($key->derive($settings->context(1)), $key->derive($badge->context(1)));
        $this->assertNotSame($key->derive($settings->context(1)), $key->derive($settings->context(2)));
        $this->assertSame($key->derive($settings->context(1)), $key->derive($settings->context(1)));
    }

    public function test_a_purpose_is_named_in_lower_camel_case_with_a_version_from_one(): void
    {
        foreach ([['Settings', 1], ['settings.key', 1], ['settings', 0]] as [$name, $version]) {
            try {
                new KeyPurpose($name, $version);
                $this->fail('A bad purpose was accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_generator_makes_a_key_of_the_version_asked_from_the_random_source(): void
    {
        $random = new FixedRandomSource;
        $random->queue(str_repeat("\x11", 32));
        $key = (new MasterKeyGenerator($random))->generate(4);

        $this->assertSame('4:'.str_repeat('11', 32), $key->toText());
    }

    public function test_a_key_is_never_serialized(): void
    {
        $key = MasterKey::fromText('1:'.str_repeat('11', 32));

        $this->expectException(\LogicException::class);
        serialize($key);
    }

    public function test_an_exported_key_holds_no_key_bytes(): void
    {
        $key = MasterKey::fromText('5:'.str_repeat('a9', 32));

        $exported = var_export($key, true);

        $this->assertStringContainsString('5', $exported);
        $this->assertStringNotContainsString(str_repeat("\xa9", 4), $exported);
        $this->assertStringNotContainsString(str_repeat('a9', 4), $exported);
        $this->assertSame('5:'.str_repeat('a9', 32), $key->toText());
    }

    public function test_the_generators_key_reads_back_from_its_text(): void
    {
        $key = (new MasterKeyGenerator(new FixedRandomSource))->generate(1);

        $this->assertSame($key->toText(), MasterKey::fromText($key->toText())->toText());
    }
}
