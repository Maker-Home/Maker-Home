<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Models\People\Person;
use App\Models\Services\ServiceTerm;

/**
 * A take of an extra service to make (docs/design.md SVC-2, SVC-3): who will hold it, on which term, who
 * acts, and for an admin's assignment whether its first term is given without charge, and why.
 */
final readonly class ServiceTake
{
    /**
     * @param  Person  $holder  Who will hold it.
     * @param  ServiceTerm  $term  The term of the service it is billed on.
     * @param  ?Person  $by  Who acts: the holder, the person who pays for them, or an admin; null for an
     *                       integration key that assigns it, which never orders a charge (PRM-14).
     * @param  bool  $assigned  Whether an admin assigns it, so a service only admins give may be given and
     *                          the holder's standing is not asked; false for a member's own take.
     * @param  bool  $withoutCharge  Whether its first term is given without charge, which only an assignment may be.
     * @param  ?string  $reason  Why it is given without charge; required then, and null otherwise.
     *
     * @throws \InvalidArgumentException When a take that is not assigned is given without charge, or a reason
     *                                   is given or missing against whether it is without charge.
     */
    public function __construct(
        public Person $holder,
        public ServiceTerm $term,
        public ?Person $by,
        public bool $assigned = false,
        public bool $withoutCharge = false,
        public ?string $reason = null,
    ) {
        if ($withoutCharge && ! $assigned) {
            throw new \InvalidArgumentException('Only an admin\'s assignment gives a service without charge.');
        }
        if ($withoutCharge !== ($reason !== null)) {
            throw new \InvalidArgumentException('A service given without charge says why, and one charged gives no reason.');
        }
    }
}
