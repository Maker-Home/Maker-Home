<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Metrics\MetricUnit;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The sessions' metric (docs/design.md REP-1, REP-4, QUE-1, EVT-6, P6): of the seats offered by the
 * published sessions that limit their seats and start this week, how many are taken, asked with
 * `events.session.view`.
 *
 * The week is Monday to Sunday, in the organization's days, of the week holding today. A session counts
 * where it is published, not canceled, not private, its people register here, and it starts in the
 * week. Its limit and its seats taken are read as {@see SessionSeats} reads them, from
 * {@see SessionRules} and {@see SeatsTaken}, once for all the sessions: one with no limit is left out, and one
 * whose limit was lowered below what was sold counts as full, never more. It reads a ceiling of sessions,
 * the earliest first; past it, the value says it is more.
 */
final readonly class SessionMetrics implements MetricSource
{
    /** The metric of the seats filled this week. */
    public const string SEATS_FILLED = 'seatsFilled';

    /** The most sessions one call reads, past which the value is more. */
    public const int CEILING = 500;

    /**
     * The statements one reading runs before the seats taken: the sessions, the settings once a process (the
     * time zone and the currency), and what the rules run for a batch (the programs, their age lines, their
     * categories, their areas and tools, and the sessions' own categories and age lines). The seats taken
     * are counted once, in the statements their counters state ({@see SeatsTaken::statements()}).
     */
    private const int STATEMENTS = 1 + 2 + 7;

    /**
     * @param  SessionRules  $rules  What each session is, its limit among it.
     * @param  SessionSeats  $seats  How each session's seats stand.
     * @param  SeatsTaken  $taken  What takes a seat, which states its statements.
     * @param  MembershipDays  $days  The organization's days.
     * @param  int  $ceiling  The most sessions one call reads.
     */
    public function __construct(
        private SessionRules $rules,
        private SessionSeats $seats,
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
            new MetricDefinition(self::SEATS_FILLED, 'Seats filled', 'Of the seats offered by the published events that limit their seats and start this week, Monday to Sunday, how many are taken.', MetricUnit::Count, Permission::EventsSessionView),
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
     * Count the seats taken and offered of this week's sessions.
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

        /** @var list<Session> $rows */
        $rows = array_values(Session::query()
            ->where('sessions.starts_at', '>=', $start)->where('sessions.starts_at', '<', $end)
            ->whereNotNull('sessions.published_at')->whereNull('sessions.canceled_at')->where('sessions.private', false)
            ->whereIn('sessions.program_id', static fn (QueryBuilder $programs): QueryBuilder => $programs->select('id')->from('programs')->where('registration', SessionRegistration::Here->value))
            ->orderBy('sessions.starts_at')->orderBy('sessions.id')
            ->limit($this->ceiling + 1)->get()->all());
        $more = count($rows) > $this->ceiling;
        $sessions = array_slice($rows, 0, $this->ceiling);
        $taken = 0;
        $offered = 0;
        if ($sessions !== []) {
            foreach ($this->seats->of($sessions, $this->rules->of($sessions)) as $seats) {
                if ($seats->limit !== null && $seats->left !== null) {
                    $offered += $seats->limit;
                    $taken += $seats->limit - $seats->left;
                }
            }
        }

        return [new MetricValue(self::SEATS_FILLED, $taken, null, $offered, null, $monday->format('Y-m-d'), $sunday->format('Y-m-d'), $more)];
    }
}
