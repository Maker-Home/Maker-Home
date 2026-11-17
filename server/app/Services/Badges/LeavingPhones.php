<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use App\Models\Badges\BadgeEnrollment;
use App\Support\Queues\HeldCount;
use Carbon\CarbonImmutable;

/**
 * The phones with a person's badge, for the Leaving queue (docs/design.md MEM-19): each that is not
 * revoked. The dates already refuse it at a door; the queue asks that it be revoked.
 */
final readonly class LeavingPhones implements LeavingSource
{
    /**
     * Phones.
     */
    #[\Override]
    public function type(): HeldType
    {
        return HeldType::Phone;
    }

    /**
     * How many phones with each person's badge are not revoked, and since the oldest was enrolled.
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
        $query = BadgeEnrollment::query()->whereNull('revoked_at');
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }
        $held = [];
        foreach ($query->groupBy('person_id')->selectRaw('person_id, count(*) as held, min(created_at) as oldest')->toBase()->get() as $row) {
            /** @var object{person_id: int|string, held: int|string, oldest: string} $row */
            $held[(int) $row->person_id] = new HeldCount(HeldType::Phone, (int) $row->held, CarbonImmutable::parse($row->oldest)->toDateTimeImmutable());
        }

        return $held;
    }
}
