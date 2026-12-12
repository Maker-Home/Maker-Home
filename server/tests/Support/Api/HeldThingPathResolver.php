<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\PathRecordResolver;
use Tests\Support\Api\People\HeldThing;
use Tests\Support\Audit\AuditedThing;

/**
 * Resolves `heldThingId` to a record that holds a thing of the audit tests, by the thing's public id, with the
 * thing's twin, the same row read a second time, loaded as its relation `twin`.
 */
final readonly class HeldThingPathResolver implements PathRecordResolver
{
    /**
     * The record that holds the thing an id names.
     *
     * @param  string  $value  The id.
     * @param  array<string, object>  $resolvedBefore  The records before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?HeldThing
    {
        $thing = (new AuditedThing)->newQuery()->where('public_id', $value)->first();
        if ($thing === null) {
            return null;
        }
        $thing->setRelation('twin', (new AuditedThing)->newQuery()->whereKey($thing->getKey())->first());

        return new HeldThing($thing);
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
