<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\PluginNonsense;
use PHPUnit\Framework\TestCase;

/**
 * A place a plugin answers (docs/design.md MSG-12): the most characters its persistent part holds is a
 * whole number of 1 or more, and anything else is nonsense.
 */
final class MessageDestinationTest extends TestCase
{
    public function test_a_persistent_most_of_zero_is_nonsense(): void
    {
        $this->assertSame(250, (new MessageDestination('C0123ABCDE', 'workshop', false, 250))->descriptionMaxLength);

        $this->expectException(PluginNonsense::class);
        new MessageDestination('C0123ABCDE', 'workshop', false, 0);
    }
}
