<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\PathRecordResolver;
use Tests\Support\Audit\AuditedThing;

/**
 * Resolves `thingId` to a thing of the audit tests, by its public id.
 */
final readonly class ThingPathResolver implements PathRecordResolver
{
    /**
     * The thing an id names.
     *
     * @param  string  $value  The id.
     * @param  array<string, object>  $resolvedBefore  The records before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AuditedThing
    {
        return (new AuditedThing)->newQuery()->where('public_id', $value)->first();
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
