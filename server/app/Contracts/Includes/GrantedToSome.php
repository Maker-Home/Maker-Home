<?php

declare(strict_types=1);

namespace App\Contracts\Includes;

use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;

/**
 * An include that is not for every caller its permission reaches (docs/design.md API-25, R577): one whose list
 * refuses some callers in its own code, or that has nothing to give some credentials. It answers, from the record
 * and the caller alone, whether this caller is given it; where it is not, {@see IncludeReader} leaves it out of
 * `included`, `includable` and `includeWaiting` with no fault logged, as it leaves out a class the caller is not
 * shown.
 */
interface GrantedToSome
{
    /**
     * Whether this caller is given the include for the record, asked once the permission is held and before
     * anything is read for it.
     *
     * @param  object  $record  The record its read answers, which the caller may read.
     * @param  Caller  $caller  Who is calling.
     */
    public function isGrantedTo(object $record, Caller $caller): bool;
}
