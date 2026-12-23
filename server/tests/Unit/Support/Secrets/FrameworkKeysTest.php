<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Secrets;

use App\Support\Secrets\FrameworkKeys;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * Laravel's key is the keyring's derived key for its purpose, with a previous key for each retired master key
 * (SEC-4).
 */
final class FrameworkKeysTest extends TestCase
{
    public function test_laravels_key_is_the_keyrings_derived_key_for_its_purpose(): void
    {
        $master = '1:'.str_repeat('ab', 32);
        $keyring = Keyring::fromText($master, null, new FixedRandomSource);

        $this->assertSame('base64:'.base64_encode($keyring->derivedKey(FrameworkKeys::purpose())), FrameworkKeys::current($master));
        $this->assertSame([], FrameworkKeys::previous($master, null));
    }

    public function test_each_retired_master_key_gives_a_previous_key(): void
    {
        $retired = '1:'.str_repeat('aa', 32);
        $previous = FrameworkKeys::previous('2:'.str_repeat('bb', 32), $retired.','.'3:'.str_repeat('cc', 32));

        $this->assertCount(2, $previous);
        $this->assertSame(FrameworkKeys::current($retired), $previous[0]);
        $this->assertNotContains(FrameworkKeys::current('2:'.str_repeat('bb', 32)), $previous);
    }

    public function test_without_a_master_key_there_is_no_key(): void
    {
        $this->assertNull(FrameworkKeys::current(null));
        $this->assertNull(FrameworkKeys::current(' '));
        $this->assertSame([], FrameworkKeys::previous(null, '1:'.str_repeat('aa', 32)));
    }

    public function test_the_key_is_thirty_two_bytes_and_not_the_master_key(): void
    {
        $master = '1:'.str_repeat('ab', 32);
        $bytes = base64_decode(substr((string) FrameworkKeys::current($master), strlen('base64:')), true);

        $this->assertSame(32, strlen((string) $bytes));
        $this->assertNotSame(substr(MasterKey::fromText($master)->toText(), 2), bin2hex((string) $bytes));
    }
}
