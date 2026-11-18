<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\ReachedPersonAnswer;
use App\Enums\PersonReachType;
use App\Support\PublicId;

/**
 * A person an answer named by a rule of its part ({@see ReachedPersonAnswer}), as the row kept for a
 * repeat records them (docs/design.md API-4, SEC-10): who, by which rule, and the record that rule asks
 * about, by its public id.
 */
final readonly class ReachedPerson
{
    /**
     * @param  PublicId  $personId  The person named.
     * @param  PersonReachType  $type  The rule that gave them to the caller.
     * @param  string  $reference  The public id of the record the rule asks about: for the roster, the registration.
     */
    public function __construct(
        public PublicId $personId,
        public PersonReachType $type,
        public string $reference,
    ) {}
}
