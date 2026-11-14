<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Services\SignIn\SigningKeys;
use App\Support\Secrets\Keyring;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The sealed file that keeps the token signing pair (docs/design.md API-15, SEC-4, SEC-64): made whole,
 * readable by its owner alone, holding no key in the clear, opened only with the master key, and sealed
 * again under a new master key.
 */
final class SigningKeysTest extends TestCase
{
    private string $folder;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/signingKeys'.bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->folder.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
        parent::tearDown();
    }

    public function test_a_pair_is_made_sealed_and_opened_again(): void
    {
        $keys = new SigningKeys($this->keyring('1:'.str_repeat('11', 32)), $this->folder.'/pair');
        $this->assertFalse($keys->exist());
        $this->assertNull($keys->load());

        $made = $keys->make();

        $sealed = (string) file_get_contents($this->folder.'/pair');
        $this->assertStringStartsWith('{enc:1.', $sealed);
        $this->assertStringNotContainsString('PRIVATE KEY', $sealed);
        $this->assertStringNotContainsString(substr($made->publicKey, 30, 40), $sealed);
        $this->assertSame(0600, fileperms($this->folder.'/pair') & 0777);
        $this->assertSame($made->privateKey, $keys->load()?->privateKey);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $made->publicKey);
        $this->assertStringNotContainsString('PRIVATE', print_r($made, true));
        $this->assertSame(['pair', 'pair.lock'], array_map('basename', glob($this->folder.'/*') ?: []), 'Nothing half written is left beside it, only the lock every writer takes.');
    }

    public function test_another_master_key_cannot_open_it_and_a_retired_one_can_until_it_is_sealed_again(): void
    {
        $old = '1:'.str_repeat('11', 32);
        $made = (new SigningKeys($this->keyring($old), $this->folder.'/pair'))->make();

        $stranger = new SigningKeys($this->keyring('1:'.str_repeat('22', 32)), $this->folder.'/pair');
        $rotated = new SigningKeys($this->keyring('2:'.str_repeat('33', 32), $old), $this->folder.'/pair');

        $this->assertNull($this->loadOrNull($stranger));
        $this->assertTrue($rotated->needsResealing());
        $this->assertSame($made->privateKey, $rotated->load()?->privateKey);
        $rotated->reseal();
        $this->assertFalse($rotated->needsResealing());
        $this->assertStringStartsWith('{enc:2.', (string) file_get_contents($this->folder.'/pair'));
        $this->assertSame($made->publicKey, $rotated->load()?->publicKey);
    }

    public function test_making_again_replaces_the_pair(): void
    {
        $keys = new SigningKeys($this->keyring('1:'.str_repeat('11', 32)), $this->folder.'/pair');
        $first = $keys->make();

        $second = $keys->make();

        $this->assertNotSame($first->publicKey, $second->publicKey);
        $this->assertSame($second->publicKey, $keys->load()?->publicKey);
    }

    public function test_sealing_again_and_making_wait_for_the_lock_another_writer_holds_and_write_nothing_past_it(): void
    {
        $old = '1:'.str_repeat('11', 32);
        $made = (new SigningKeys($this->keyring($old), $this->folder.'/pair'))->make();
        $rotated = new SigningKeys($this->keyring('2:'.str_repeat('33', 32), $old), $this->folder.'/pair', 0.0);
        $replacing = fopen($this->folder.'/pair.lock', 'c');
        $this->assertIsResource($replacing);
        $this->assertTrue(flock($replacing, LOCK_EX), 'A replacement holds the lock while it writes.');

        $resealRefused = null;
        $makeRefused = null;
        try {
            $rotated->reseal();
        } catch (\RuntimeException $refused) {
            $resealRefused = $refused->getMessage();
        }
        try {
            $rotated->make();
        } catch (\RuntimeException $refused) {
            $makeRefused = $refused->getMessage();
        }
        flock($replacing, LOCK_UN);
        fclose($replacing);
        $rotated->reseal();

        $this->assertStringContainsString('being written by another process', (string) $resealRefused);
        $this->assertStringContainsString('being written by another process', (string) $makeRefused);
        $this->assertSame($made->publicKey, $rotated->load()?->publicKey, 'Nothing was written while the lock was held.');
        $this->assertStringStartsWith('{enc:2.', (string) file_get_contents($this->folder.'/pair'));
    }

    /**
     * A keyring from master key text.
     *
     * @param  string  $master  The current master key.
     * @param  ?string  $retired  Retired master keys.
     */
    private function keyring(string $master, ?string $retired = null): Keyring
    {
        return Keyring::fromText($master, $retired, new FixedRandomSource);
    }

    /**
     * What a keyring reads of the pair, or null when it cannot open it.
     *
     * @param  SigningKeys  $keys  The pair's file as that keyring opens it.
     */
    private function loadOrNull(SigningKeys $keys): ?string
    {
        try {
            return $keys->load()?->privateKey;
        } catch (\RuntimeException) {
            return null;
        }
    }
}
