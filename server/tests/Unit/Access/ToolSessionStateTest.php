<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Models\Access\ToolSession;
use App\Support\Access\ToolSessionState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Where a tool session stands at a moment (docs/design.md ACC-9, P6), worked out from its own start and
 * ends: open before its limit with no end heard, its length running; ended at the end heard, reported;
 * ended at its limit once it has passed with no end heard, as its time up and not reported, its length to
 * the limit.
 */
final class ToolSessionStateTest extends TestCase
{
    public function test_open_before_its_limit_ended_at_the_end_heard_and_at_its_limit_once_passed(): void
    {
        $start = CarbonImmutable::now()->startOfSecond();
        $session = new ToolSession;
        $session->setRawAttributes(['started_at' => $start->format('Y-m-d H:i:s.uP'), 'ends_by' => $start->addSeconds(600)->format('Y-m-d H:i:s.uP'), 'ended_at' => null, 'end_reason' => null]);

        $open = ToolSessionState::of($session, $start->addSeconds(599));
        $this->assertSame([true, null, null, false, 599], [$open->open, $open->endedAt, $open->endReason, $open->endReported, $open->seconds]);
        $atLimit = ToolSessionState::of($session, $start->addSeconds(600));
        $this->assertSame([false, ToolSessionEndReason::TimeUp, false, 600], [$atLimit->open, $atLimit->endReason, $atLimit->endReported, $atLimit->seconds]);
        $this->assertEquals($start->addSeconds(600)->toDateTimeImmutable(), $atLimit->endedAt);
        $this->assertSame(600, ToolSessionState::of($session, $start->addDays(3))->seconds, 'Its length stops at its limit.');

        $session->setRawAttributes([...$session->getAttributes(), 'ended_at' => $start->addSeconds(125)->format('Y-m-d H:i:s.uP'), 'end_reason' => 'done']);
        $ended = ToolSessionState::of($session, $start->addSeconds(30));
        $this->assertSame([false, ToolSessionEndReason::Done, true, 125], [$ended->open, $ended->endReason, $ended->endReported, $ended->seconds]);
    }
}
