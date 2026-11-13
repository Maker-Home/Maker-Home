<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands;

use App\Contracts\RandomSource;
use App\Support\Secrets\MasterKey;
use Tests\Support\FixedRandomSource;
use Tests\TestCase;

final class GenerateKeyCommandTest extends TestCase
{
    public function test_it_prints_a_new_key_in_the_form_the_keyring_reads(): void
    {
        $random = new FixedRandomSource;
        // The command run's request id takes the first 16 bytes, the key the next 32.
        $random->queue(str_repeat("\x00", 16).str_repeat("\x11", 32));
        $this->app->instance(RandomSource::class, $random);

        [$exit, $printed] = $this->runCommand('mh:config:generate-key');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("MH_ENCRYPTION_KEY='1:".str_repeat('11', 32)."'", $printed);
        $this->assertSame(1, MasterKey::fromText('1:'.str_repeat('11', 32))->version);
    }

    public function test_a_replacement_key_takes_the_version_asked(): void
    {
        [$exit, $printed] = $this->runCommand('mh:config:generate-key', ['--key-version' => '2']);

        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression("/MH_ENCRYPTION_KEY='2:[0-9a-f]{64}'/", $printed);
    }

    public function test_a_version_that_is_not_a_whole_number_from_one_is_refused(): void
    {
        [$exit, $printed] = $this->runCommand('mh:config:generate-key', ['--key-version' => '0']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('whole number from 1 up', $printed);
    }
}
