<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\Middleware\KeepIdempotency;
use App\Support\Api\ReachedPerson;

/**
 * An answer that names a person whom a rule of its own part gave the caller, beside the visibility
 * classes (docs/design.md API-4, SEC-10, R129): a person on a class's roster is named to an instructor of
 * the class by the roster's rule, whatever the instructor sees of them elsewhere. The answer writer
 * records each one written, and an answer kept for a repeat is served again only while that rule still
 * gives the person to the caller ({@see KeepIdempotency}).
 */
interface ReachedPersonAnswer
{
    /**
     * The person named, the rule that gave them and what that rule asks about.
     */
    public function reachedPerson(): ReachedPerson;
}
