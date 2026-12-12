<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Permissions\RoleGrantStatus;
use App\Models\Certifications\Certification;

/**
 * Where a holding of a role stands against the certifications its role needs (docs/design.md PRM-7,
 * PRM-8, CERT-8): each one that does not count for its holder now, and the first day on which one that
 * counts stops counting, where that day is inside the window the CERT-8 warning is sent in, with the
 * certifications that stop on it. A role that carries the global admin permission keeps working, and its
 * holding answers what it lacks all the same.
 */
final readonly class GrantNeeds
{
    /**
     * @param  list<UnmetNeed>  $unmet  The needed certifications that do not count for the holder now, in the order the certifications were made.
     * @param  ?string  $stopsOn  The first day a needed certification that is due for renewal stops counting, `Y-m-d`; null for none.
     * @param  RoleGrantStatus  $status  Whether the holding counts: stopped where it lacks one and its role carries no global admin permission.
     * @param  list<Certification>  $stopsOnCertifications  The needed certifications that count for the holder and stop counting on `stopsOn`, in the order the certifications were made; empty where `stopsOn` is null.
     */
    public function __construct(
        public array $unmet,
        public ?string $stopsOn,
        public RoleGrantStatus $status,
        public array $stopsOnCertifications = [],
    ) {}

    /**
     * Nothing lacking and nothing due: the answer for a holding of a role that needs nothing.
     */
    public static function none(): self
    {
        return new self([], null, RoleGrantStatus::Counting);
    }
}
