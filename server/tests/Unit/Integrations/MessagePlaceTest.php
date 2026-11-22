<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\PluginNonsense;
use PHPUnit\Framework\TestCase;

/**
 * A place a plugin answers (docs/design.md MSG-12): the most characters its persistent part holds is a
 * whole number of 1 or more, and anything else is nonsense.
 */
final class MessagePlaceTest extends TestCase
{
    public function test_a_persistent_most_of_zero_is_nonsense(): void
    {
        $this->assertSame(250, (new MessagePlace('C0123ABCDE', 'workshop', false, 250))->persistentMost);

        $this->expectException(PluginNonsense::class);
        new MessagePlace('C0123ABCDE', 'workshop', false, 0);
    }
}
