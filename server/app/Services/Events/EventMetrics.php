<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Enums\Metrics\MetricUnit;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Memberships\MembershipDays;
use App\Support\Events\SeatsTaken;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;
use Illuminate\Database\Query\Builder;

/**
 * The events' metric (docs/design.md REP-1, REP-4, QUE-1, EVT-6, P6): of the seats offered by the
 * published events that limit their seats and first meet this week, how many are taken, asked with
 * `events.event.viewAll`.
 *
 * The week is Monday to Sunday, in the organization's days, of the week holding today. An event counts
 * where it is published, not canceled, not private, its people register here, and its first meeting
 * starts in the week. Its limit and its seats taken are read as {@see EventSeats} reads them, from
 * {@see EventRules} and {@see SeatsTaken}, once for all the events: one with no limit is left out, and one
 * whose limit was lowered below what was sold counts as full, never more. It reads a ceiling of events,
 * the earliest first; past it, the value says it is more.
 */
final readonly class EventMetrics implements MetricSource
{
    /** The metric of the seats filled this week. */
    public const string SEATS_FILLED = 'seatsFilled';

    /** The most events one call reads, past which the value is more. */
    public const int CEILING = 500;

    /**
     * The statements one reading runs before the seats taken: the events, the settings once a process (the
     * time zone and the currency), and what the rules run for a batch (the courses, their age lines, their
     * categories, their areas and tools, and the events' own categories and age lines). The seats taken
     * are counted once, in the statements their counters state ({@see SeatsTaken::statements()}).
     */
    private const int STATEMENTS = 1 + 2 + 7;

    /**
     * @param  EventRules  $rules  What each event is, its limit among it.
     * @param  EventSeats  $seats  How each event's seats stand.
     * @param  SeatsTaken  $taken  What takes a seat, which states its statements.
     * @param  MembershipDays  $days  The organization's days.
     * @param  int  $ceiling  The most events one call reads.
     */
    public function __construct(
        private EventRules $rules,
        private EventSeats $seats,
        private SeatsTaken $taken,
        private MembershipDays $days,
        private int $ceiling = self::CEILING,
    ) {}

    /**
     * Its one metric.
     *
     * @return list<MetricDefinition>
     */
    #[\Override]
    public function metrics(): array
    {
        return [
            new MetricDefinition(self::SEATS_FILLED, 'Seats filled', 'Of the seats offered by the published events that limit their seats and first meet this week, Monday to Sunday, how many are taken.', MetricUnit::Count, Permission::EventsEventViewAll),
        ];
    }

    /**
     * The most statements one reading runs.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS + $this->taken->statements();
    }

    /**
     * Count the seats taken and offered of this week's events.
     *
     * @param  list<string>  $keys  The keys asked for.
     * @param  \DateTimeImmutable  $now  The moment.
     * @return list<MetricValue>
     */
    #[\Override]
    public function read(array $keys, \DateTimeImmutable $now): array
    {
        if (! in_array(self::SEATS_FILLED, $keys, true)) {
            return [];
        }
        $today = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->days->dayOf($now), new \DateTimeZone('UTC'));
        if ($today === false) {
            throw new \LogicException('Today is not a day.');
        }
        $monday = $today->modify('-'.((int) $today->format('N') - 1).' days');
        $sunday = $monday->modify('+6 days');
        $start = $this->days->startOf($monday->format('Y-m-d'))->format('Y-m-d H:i:s.uP');
        $end = $this->days->startOf($monday->modify('+7 days')->format('Y-m-d'))->format('Y-m-d H:i:s.uP');

        $firsts = EventMeeting::query()->selectRaw('event_id, min(starts_at) as first_start')
            ->where('starts_at', '>=', $start)->where('starts_at', '<', $end)->groupBy('event_id');
        /** @var list<Event> $rows */
        $rows = array_values(Event::query()->select('events.*')
            ->joinSub($firsts, 'firsts', 'firsts.event_id', '=', 'events.id')
            ->whereNotNull('events.published_at')->whereNull('events.canceled_at')->where('events.private', false)
            ->where('events.registration', EventRegistration::Here->value)
            ->whereNotExists(static fn (Builder $earlier): Builder => $earlier->from('event_meetings as earlier')
                ->whereColumn('earlier.event_id', 'events.id')->where('earlier.starts_at', '<', $start))
            ->orderBy('firsts.first_start')->orderBy('events.id')
            ->limit($this->ceiling + 1)->get()->all());
        $more = count($rows) > $this->ceiling;
        $events = array_slice($rows, 0, $this->ceiling);
        $taken = 0;
        $offered = 0;
        if ($events !== []) {
            foreach ($this->seats->of($events, $this->rules->of($events)) as $seats) {
                if ($seats->limit !== null && $seats->left !== null) {
                    $offered += $seats->limit;
                    $taken += $seats->limit - $seats->left;
                }
            }
        }

        return [new MetricValue(self::SEATS_FILLED, $taken, null, $offered, null, $monday->format('Y-m-d'), $sunday->format('Y-m-d'), $more)];
    }
}
