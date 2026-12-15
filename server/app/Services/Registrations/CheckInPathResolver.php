<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResolver;
use App\Models\Registrations\EventCheckIn;

/**
 * The path parameter of a check-in (docs/design.md EVT-9, SEC-10): `eventCheckInId`, the check-in the id
 * names. The layer then asks the permission function about it as a record of its event, which its
 * instructors reach.
 */
final readonly class CheckInPathResolver implements PathRecordResolver
{
    /**
     * The record an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  What came before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?EventCheckIn
    {
        return EventCheckIn::query()->where('public_id', $value)->first();
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
