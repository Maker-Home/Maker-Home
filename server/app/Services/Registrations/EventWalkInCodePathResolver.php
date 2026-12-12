<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResolver;
use App\Models\Registrations\EventWalkInCode;

/**
 * Resolves `eventWalkInCodeId` in a path to its event walk-in code (docs/design.md EVT-40, SEC-10). Its id
 * alone is no credential: the read asks its secret too.
 */
final readonly class EventWalkInCodePathResolver implements PathRecordResolver
{
    /**
     * @param  EventWalkInCodes  $codes  The codes.
     */
    public function __construct(private EventWalkInCodes $codes) {}

    /**
     * The code an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?EventWalkInCode
    {
        return $this->codes->find($value);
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
