<?php

declare(strict_types=1);

namespace App\Services\PrintedCodes;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use App\Models\PrintedCodes\PrintedCode;
use App\Support\Queues\HeldCount;
use Carbon\CarbonImmutable;

/**
 * The printed codes a person still holds, for the Leaving queue (docs/design.md MEM-19): each of theirs
 * that is not revoked. The dates already refuse it at a door; the queue asks that it be taken back.
 */
final readonly class LeavingPrintedCodes implements LeavingSource
{
    /**
     * Printed codes.
     */
    #[\Override]
    public function type(): HeldType
    {
        return HeldType::PrintedCode;
    }

    /**
     * How many printed codes each person holds that are not revoked, and since the oldest was made.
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
        $query = PrintedCode::query()->whereNull('revoked_at');
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }
        $held = [];
        foreach ($query->groupBy('person_id')->selectRaw('person_id, count(*) as held, min(created_at) as oldest')->toBase()->get() as $row) {
            /** @var object{person_id: int|string, held: int|string, oldest: string} $row */
            $held[(int) $row->person_id] = new HeldCount(HeldType::PrintedCode, (int) $row->held, CarbonImmutable::parse($row->oldest)->toDateTimeImmutable());
        }

        return $held;
    }
}
