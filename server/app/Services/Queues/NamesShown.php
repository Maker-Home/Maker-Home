<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Whether a caller may see a person's name on a queue item (docs/design.md SEC-10): the permission
 * function's answer for the name's visibility class, asked for each person once. An item names a person
 * only to a caller who may see their name, and otherwise names nobody.
 */
final readonly class NamesShown
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * The question for one caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Person): bool
     */
    public function for(Caller $caller): \Closure
    {
        $known = [];

        return function (Person $person) use ($caller, &$known): bool {
            return $known[$person->public_id] ??= in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
        };
    }
}
