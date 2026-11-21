<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use App\Models\Events\EventInstructor;
use App\Support\Queues\HeldCount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The coming events a person still teaches or hosts, for the Leaving queue (docs/design.md MEM-19,
 * EVT-11): each event they are an instructor of that is not canceled and has a meeting that has not
 * ended, read as a coming registration is read.
 */
final readonly class LeavingInstructorDuties implements LeavingSource
{
    /**
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(private ClockInterface $clock) {}

    /**
     * Instructor duties.
     */
    #[\Override]
    public function type(): HeldType
    {
        return HeldType::InstructorDuty;
    }

    /**
     * How many coming events each person teaches or hosts, and since the oldest of those duties was given.
     *
     * @param  ?list<int>  $personKeys  The people's row keys; null for everyone.
     * @return array<int, HeldCount>
     */
    #[\Override]
    public function heldBy(?array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
        $query = EventInstructor::query()
            ->whereExists(static function (QueryBuilder $event): void {
                $event->selectRaw('1')->from('events')->whereColumn('events.id', 'event_instructors.event_id')->whereNull('events.canceled_at');
            })
            ->whereExists(static function (QueryBuilder $meeting) use ($now): void {
                $meeting->selectRaw('1')->from('event_meetings')->whereColumn('event_meetings.event_id', 'event_instructors.event_id')->where('event_meetings.ends_at', '>', $now);
            });
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }
        $held = [];
        foreach ($query->groupBy('person_id')->selectRaw('person_id, count(*) as held, min(created_at) as oldest')->toBase()->get() as $row) {
            /** @var object{person_id: int|string, held: int|string, oldest: string} $row */
            $held[(int) $row->person_id] = new HeldCount(HeldType::InstructorDuty, (int) $row->held, CarbonImmutable::parse($row->oldest)->toDateTimeImmutable());
        }

        return $held;
    }
}
