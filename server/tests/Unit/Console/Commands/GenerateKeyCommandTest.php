<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands;

use App\Contracts\RandomSource;
use App\Support\PublicId;
use App\Support\Secrets\MasterKey;
use Tests\Support\FixedRandomSource;
use Tests\TestCase;

/**
 * `mh config generate-key` prints a new key in the form the keyring reads, at the next version unless told.
 */
final class GenerateKeyCommandTest extends TestCase
{
    public function test_it_prints_a_new_key_in_the_form_the_keyring_reads(): void
    {
        $random = new FixedRandomSource;
        // The command run's request id takes the first bytes, one a character, the key the next 32.
        $random->queue(str_repeat("\x00", PublicId::LENGTH).str_repeat("\x11", 32));
        $this->swap(RandomSource::class, $random);
        config(['app.keyring.master_key' => null]);

        [$exit, $printed] = $this->runCommand('mh:config:generate-key');

        $this->assertSame(0, $exit);
        $key = preg_match("/MH_ENCRYPTION_KEY='([^']+)'/", $printed, $printedKey) === 1 ? $printedKey[1] : '';
        $this->assertSame('1:'.str_repeat('11', 32), $key);
        $this->assertSame(1, MasterKey::fromText($key)->version);
    }

    public function test_a_replacement_key_takes_the_next_version_unless_told(): void
    {
        config(['app.keyring.master_key' => '3:'.str_repeat('ab', 32)]);

        [$exit, $printed] = $this->runCommand('mh:config:generate-key');
        [$askedExit, $askedPrinted] = $this->runCommand('mh:config:generate-key', ['--key-version' => '7']);

        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression("/MH_ENCRYPTION_KEY='4:[0-9a-f]{64}'/", $printed);
        $this->assertSame(0, $askedExit);
        $this->assertMatchesRegularExpression("/MH_ENCRYPTION_KEY='7:[0-9a-f]{64}'/", $askedPrinted);
    }

    public function test_a_version_not_above_the_current_keys_is_refused(): void
    {
        config(['app.keyring.master_key' => '3:'.str_repeat('ab', 32)]);

        [$exit, $printed] = $this->runCommand('mh:config:generate-key', ['--key-version' => '3']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('version 4 or above', $printed);
        $this->assertStringNotContainsString('MH_ENCRYPTION_KEY=', $printed);
    }

    public function test_a_version_that_is_not_a_whole_number_from_one_is_refused(): void
    {
        [$exit, $printed] = $this->runCommand('mh:config:generate-key', ['--key-version' => '0']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('whole number from 1 up', $printed);
    }
}
