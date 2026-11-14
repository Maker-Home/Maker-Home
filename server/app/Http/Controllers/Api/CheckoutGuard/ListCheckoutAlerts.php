<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\CheckoutGuard\CheckoutAlert;
use App\Http\Resources\CheckoutGuard\CheckoutAlertList;
use App\Services\CheckoutGuard\CheckoutAttemptCounts;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * List the checkout guard's alerts (docs/design.md SEC-12, W-69): each source whose declines in the
 * guard's window reached the first number, the one declined last first, so an admin can block a range
 * and review what got through.
 *
 * An address, a link and an event are named; an email address and a payment method are kept only as
 * fingerprints, and are listed by kind alone.
 */
final readonly class ListCheckoutAlerts
{
    /**
     * @param  CheckoutAttemptCounts  $counts  The counts.
     * @param  CheckoutConditions  $conditions  The numbers and the window.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private CheckoutAttemptCounts $counts,
        private CheckoutConditions $conditions,
        private ClockInterface $clock,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return CheckoutAlertList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): CheckoutAlertList|Refusal
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $page = $this->counts->reached($this->conditions->challengeDeclines(), $this->conditions->windowStart($now), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $pauseAt = $this->conditions->pauseDeclines();
        $items = [];
        foreach ($page->items as $row) {
            $source = CheckoutGuardSource::from((string) $row->source_kind);
            $items[] = new CheckoutAlert(
                $source,
                $source->shown() ? (string) $row->source_key : null,
                (int) $row->attempts,
                (int) $row->declines,
                (int) $row->declines >= $pauseAt,
                CarbonImmutable::parse((string) $row->first_at)->utc(),
                CarbonImmutable::parse((string) $row->last_at)->utc(),
            );
        }

        return new CheckoutAlertList($items, $page->nextCursor);
    }
}
