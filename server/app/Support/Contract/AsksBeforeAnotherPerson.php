<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\ResolveInputIds;

/**
 * A permission a call needs, for every record, to name a person other than the caller in a field of its request,
 * such as sending a test of a message to someone else (docs/design.md SEC-10, PRM-15). The step that resolves the
 * input's ids ({@see ResolveInputIds}) asks it before it asks whether the caller may address the person, so a caller
 * without it is refused with that permission whether the id names a person or nobody, and is told nothing of either.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class AsksBeforeAnotherPerson
{
    /**
     * @param  string  $field  The field, by its full path: `toPersonId`.
     * @param  Permission  $permission  The permission asked for every record.
     */
    public function __construct(
        public string $field,
        public Permission $permission,
    ) {}
}
