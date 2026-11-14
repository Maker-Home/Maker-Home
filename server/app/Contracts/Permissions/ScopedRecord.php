<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\Permissions\RecordsUnderSubjects;
use Illuminate\Database\Eloquent\Model;

/**
 * A record that says which subjects of a scoped token it is under (docs/design.md API-24, SEC-32,
 * SEC-33): a case's charge is under the case a pay link was issued for. A record can answer only for a
 * subject of its own part or of a part built before it; a subject built later says what is under it
 * through {@see RecordsUnderSubjects}. The permission function asks the record
 * first and then that registry.
 */
interface ScopedRecord
{
    /**
     * Whether the record is under the subject a token was issued for.
     *
     * @param  Model  $subject  The record the token was issued for.
     */
    public function isUnder(Model $subject): bool;
}
