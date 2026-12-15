<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\Resources\Reference;
use App\Support\PublicId;

/**
 * A record that another record's answer may mention (docs/design.md API-4): it is given there as one standard
 * reference, its id and its name ({@see Reference}), whatever its type.
 */
interface Referable
{
    /**
     * The record's public id, as a reference names it.
     */
    public function referenceId(): PublicId;

    /**
     * The name the record is mentioned by: a person's display name, a session's title, a pricing level's name.
     */
    public function referenceName(): string;
}
