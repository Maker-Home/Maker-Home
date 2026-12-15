<?php

declare(strict_types=1);

namespace App\Services\Admin\Closures;

use App\ApiClient\ApiPool;
use App\ApiClient\EventState;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Closures\PeriodEvent;
use App\Support\Admin\Events\EventStates;

/**
 * The events in a closure's period (docs/design.md EVT-27), read with the operation that lists events,
 * `listEvents`, in every state, as it lists them to an admin who reads every event, over a span of days,
 * page after page. An event is in the period where it starts before the period ends and ends after it
 * starts, as the server reads it. The span asked starts the day before the period's first day, where the
 * organization is, so an event that began the evening before is found too. The whole span is one list,
 * however long the period: the list holds an admin who reads every event to its page alone. The events
 * are in the order of their start.
 */
final readonly class PeriodEvents
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read: more events than a closure can name. */
    private const int MOST_PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's zone, in which the span's days are given.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The events in the period in these states.
     *
     * @param  \DateTimeImmutable  $startsAt  When the period starts.
     * @param  \DateTimeImmutable  $endsAt  When it ends.
     * @param  list<EventState>  $states  The states kept: published alone while declaring, and canceled
     *                                    beside it on a closure's own page.
     * @return list<PeriodEvent>|Refusal The events, or the list's refusal.
     */
    public function between(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, array $states): array|Refusal
    {
        $zone = $this->time->zone();
        $from = $startsAt->setTimezone($zone)->modify('-1 day')->format('Y-m-d');
        $until = $endsAt->setTimezone($zone)->format('Y-m-d');
        if ($until < $from) {
            $until = $from;
        }
        $found = [];
        $every = EventStates::every();
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $events = $this->pool->listEvents(from: $from, until: $until, state: $every, cursor: $cursor, limit: self::PAGE)->answer();
            if ($events instanceof Refusal) {
                return $events;
            }
            foreach ($events->items as $event) {
                if ($event->startsAt < $endsAt && $event->endsAt > $startsAt && in_array($event->state, $states, true)) {
                    $found[] = new PeriodEvent($event);
                }
            }
            $cursor = $events->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        usort($found, static fn (PeriodEvent $one, PeriodEvent $other): int => $one->event->startsAt <=> $other->event->startsAt);

        return $found;
    }
}
