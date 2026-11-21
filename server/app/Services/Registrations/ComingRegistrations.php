<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The coming registrations (docs/design.md ADM-1, MEM-19): a registration that is not canceled, for an
 * event that is not canceled, that has a meeting that has not ended. This is the one place that says what
 * a coming registration is: the Leaving queue counts what a person still holds by it, and the list of
 * people keeps to those who have, or have not, one by it.
 */
final readonly class ComingRegistrations
{
    /**
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(private ClockInterface $clock) {}

    /**
     * The coming registrations, now.
     *
     * @return Builder<Registration>
     */
    public function query(): Builder
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');

        return Registration::query()
            ->whereNull('canceled_at')
            ->whereExists(static function (QueryBuilder $event): void {
                $event->selectRaw('1')->from('events')->whereColumn('events.id', 'event_registrations.event_id')->whereNull('events.canceled_at');
            })
            ->whereExists(static function (QueryBuilder $meeting) use ($now): void {
                $meeting->selectRaw('1')->from('event_meetings')->whereColumn('event_meetings.event_id', 'event_registrations.event_id')->where('event_meetings.ends_at', '>', $now);
            });
    }

    /**
     * The row keys of the people who hold a coming registration now (`event_registrations.person_id`), for
     * a list to keep to or leave out.
     */
    public function holders(): QueryBuilder
    {
        return $this->query()->select('event_registrations.person_id')->toBase();
    }
}
