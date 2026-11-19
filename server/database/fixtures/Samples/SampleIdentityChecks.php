<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\ActedBy;

/**
 * The sample set's identity checks (docs/design.md CERT-15, MEM-18): before a sample person is granted a
 * certification that requires an ID check, the sample admin records that their ID was checked, through the
 * identity checks part as an admin would, where none is on record. A person with one on record is left as
 * they are, so a second load adds nothing. Nobody records their own, so the sample admin is never checked
 * here.
 */
final readonly class SampleIdentityChecks
{
    /**
     * @param  IdentityChecks  $checks  Records each check.
     */
    public function __construct(private IdentityChecks $checks) {}

    /**
     * Record a person's ID check where any of some certifications about to be granted requires one and none
     * is on record.
     *
     * @param  Person  $person  Who is about to be granted them.
     * @param  list<Certification>  $certifications  What.
     * @param  Person  $admin  The sample admin, who checks.
     * @return int How many checks were recorded: one or none.
     */
    public function before(Person $person, array $certifications, Person $admin): int
    {
        $requires = array_filter($certifications, static fn (Certification $certification): bool => $certification->requires_id_check === true) !== [];
        if (! $requires || $person->id === $admin->id || $this->checks->latestOf([$person->id]) !== []) {
            return 0;
        }
        $this->checks->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($admin));

        return 1;
    }
}
