<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use App\Models\AccessCards\AccessCard;
use App\Support\Queues\HeldCount;
use Carbon\CarbonImmutable;

/**
 * The access cards still assigned to a person, for the Leaving queue (docs/design.md MEM-19, ACC-4): each
 * not unassigned. The dates already refuse it at a door; the queue asks that it be taken back. Only how
 * many are counted: no card's number is read.
 */
final readonly class LeavingAccessCards implements LeavingSource
{
    /**
     * Access cards.
     */
    #[\Override]
    public function type(): HeldType
    {
        return HeldType::AccessCard;
    }

    /**
     * How many access cards are assigned to each person now, and since the oldest was assigned.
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
        $query = AccessCard::query()->whereNull('unassigned_at');
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }
        $held = [];
        foreach ($query->groupBy('person_id')->selectRaw('person_id, count(*) as held, min(created_at) as oldest')->toBase()->get() as $row) {
            /** @var object{person_id: int|string, held: int|string, oldest: string} $row */
            $held[(int) $row->person_id] = new HeldCount(HeldType::AccessCard, (int) $row->held, CarbonImmutable::parse($row->oldest)->toDateTimeImmutable());
        }

        return $held;
    }
}
