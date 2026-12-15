<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Services\Programs\ProgramCertifications;

/**
 * What a making or a change of a program sets of its certifications (docs/design.md CERT-1, CERT-5), each
 * certification found, reached by the caller and taken for update: what it grants, what it refreshes and what
 * it requires before registering, each whole, and each null where it was not sent. Made by
 * {@see ProgramCertifications::choose()}.
 */
final readonly class ProgramCertificationChoice
{
    /**
     * @param  ?list<int>  $granted  The row keys of the certifications it grants from now, named or kept; null where not sent.
     * @param  list<int>  $grantedNamed  The row keys of those it grants from now that it did not grant before: each newly
     *                                   named, taken for update and one the caller may manage. Only these are written
     *                                   with the program.
     * @param  list<int>  $grantedCleared  The row keys of those it grants now that it grants no longer: each one
     *                                     dropped that the caller may manage, and nothing else.
     * @param  ?list<int>  $required  The row keys of the certifications it requires from now, named or kept; null where not sent.
     * @param  ?list<int>  $refreshed  The row keys of the certifications it refreshes from now, named or kept; null where not sent.
     * @param  list<int>  $refreshedNamed  The row keys of those it refreshes from now that it did not refresh before, as for granting.
     * @param  list<int>  $refreshedCleared  The row keys of those it refreshes now that it refreshes no longer, as for granting.
     */
    public function __construct(
        public ?array $granted,
        public array $grantedNamed,
        public array $grantedCleared,
        public ?array $required,
        public ?array $refreshed = null,
        public array $refreshedNamed = [],
        public array $refreshedCleared = [],
    ) {}
}
