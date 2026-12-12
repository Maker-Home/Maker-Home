<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Http\Requests\RateLimits\ListRateLimitHitsRequest;
use App\Http\Resources\RateLimits\RateLimitHit;
use App\Http\Resources\RateLimits\RateLimitHitList;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * See what is being limited (docs/design.md SEC-7, SEC-28): each source or target over a limit now, with
 * the seconds until it may call again.
 */
final readonly class ListRateLimitHits
{
    /**
     * @param  SecurityEvents  $events  The counted refusals.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private SecurityEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * One page of the hits.
     *
     * @param  ListRateLimitHitsRequest  $request  The class asked for, and the page.
     * @return RateLimitHitList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListRateLimitHitsRequest $request): RateLimitHitList|Refusal
    {
        $page = $this->events->hits($request->rateLimitClass(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $now = CarbonImmutable::instance($this->clock->now());
        $items = [];
        foreach ($page->items as $row) {
            $endsAt = CarbonImmutable::parse((string) $row->window_ends_at);
            $items[] = new RateLimitHit(
                (string) $row->rate_limit_class,
                CountedBy::from((string) $row->counted_by),
                (string) $row->subject,
                CarbonImmutable::parse((string) $row->first_at),
                max(0, (int) ceil($now->diffInSeconds($endsAt, false))),
            );
        }

        return new RateLimitHitList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
