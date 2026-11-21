<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use App\Support\Queues\HeldCount;
use Carbon\CarbonImmutable;

/**
 * The coming registrations a person still holds, for the Leaving queue (docs/design.md MEM-19): each of
 * their registrations that {@see ComingRegistrations}, the one place that says what a coming registration
 * is, counts as coming: not canceled, for an event that is not canceled and has a meeting that has not
 * ended. The list of people keeps to those who have one by the same rule.
 */
final readonly class LeavingRegistrations implements LeavingSource
{
    /**
     * @param  ComingRegistrations  $coming  The coming registrations.
     */
    public function __construct(private ComingRegistrations $coming) {}

    /**
     * Registrations.
     */
    #[\Override]
    public function type(): HeldType
    {
        return HeldType::Registration;
    }

    /**
     * How many coming registrations each person holds, and since the oldest of them was made.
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
        $query = $this->coming->query();
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }
        $held = [];
        foreach ($query->groupBy('person_id')->selectRaw('person_id, count(*) as held, min(created_at) as oldest')->toBase()->get() as $row) {
            /** @var object{person_id: int|string, held: int|string, oldest: string} $row */
            $held[(int) $row->person_id] = new HeldCount(HeldType::Registration, (int) $row->held, CarbonImmutable::parse($row->oldest)->toDateTimeImmutable());
        }

        return $held;
    }
}
