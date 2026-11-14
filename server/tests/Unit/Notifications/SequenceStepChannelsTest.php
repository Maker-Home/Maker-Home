<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Notifications\Channel;
use App\Support\Notifications\SequenceStepChannels;
use PHPUnit\Framework\TestCase;

/**
 * The channels of a step being sent (docs/design.md NTF-4): named for the step's origin for exactly as
 * long as its send, a send that throws included, and for no other origin.
 */
final class SequenceStepChannelsTest extends TestCase
{
    public function test_a_steps_channels_last_as_long_as_its_send(): void
    {
        $channels = new SequenceStepChannels;

        $during = $channels->during('stepOrigin', [Channel::Text], static fn (): ?array => $channels->of('stepOrigin'));
        try {
            $channels->during('failingOrigin', [Channel::Email], static function (): never {
                throw new \RuntimeException('The send failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([Channel::Text], $during);
        $this->assertNull($channels->of('stepOrigin'));
        $this->assertNull($channels->of('failingOrigin'));
        $this->assertNull($channels->of(null));
    }
}
