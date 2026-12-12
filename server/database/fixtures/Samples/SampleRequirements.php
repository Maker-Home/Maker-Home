<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\Minors;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\CertificationRequirements;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Memberships\MembershipDays;
use App\Services\Requirements\Requirements;
use App\Support\ActedBy;
use Database\Fixtures\AccessCardFixture;

/**
 * What the sample set gives a person before a certification is granted to them (docs/design.md CERT-15, ACC-30):
 * each requirement of the certifications' joined lists the person does not meet now, given as a person would
 * get it. An agreement is signed now, by a person under 18 beside their guardian; the ID check is recorded by
 * the sample admin, and nobody records their own; an access card is assigned. A requirement met already is left
 * as it is, so a second load adds nothing.
 */
final readonly class SampleRequirements
{
    /**
     * @param  CertificationRequirements  $requirements  What each certification's joined list asks, and what the person does not meet.
     * @param  PeopleSamples  $people  Signs an agreement as the samples sign it.
     * @param  IdentityChecks  $checks  Records each ID check.
     * @param  AccessCardFixture  $cards  Assigns each card.
     * @param  Minors  $minors  Whether the person is under 18.
     * @param  GuardianshipRepository  $guardianships  The guardian who signs beside a person under 18.
     * @param  MembershipDays  $days  The moment now.
     * @param  Requirements  $lists  The agreement each requirement names.
     */
    public function __construct(
        private CertificationRequirements $requirements,
        private PeopleSamples $people,
        private IdentityChecks $checks,
        private AccessCardFixture $cards,
        private Minors $minors,
        private GuardianshipRepository $guardianships,
        private MembershipDays $days,
        private Requirements $lists,
    ) {}

    /**
     * Give a person each requirement of some certifications about to be granted to them that they do not meet
     * now.
     *
     * @param  Person  $person  Who is about to be granted them.
     * @param  list<Certification>  $certifications  What.
     * @param  Person  $admin  The sample admin, who records an ID check.
     * @return ?int How many records were made: a signature, a check or a card each; null where what is asked
     *              cannot be given, an agreement for a person under 18 with no guardian on record or the ID
     *              check of the sample admin, when nothing is given and the caller does not grant them.
     *
     * @throws \LogicException When a certification asks a badge alone, which the samples never ask.
     */
    public function before(Person $person, array $certifications, Person $admin): ?int
    {
        $unmet = $this->requirements->unmet([$person], $certifications, $this->days->now())[$person->id] ?? [];
        $asked = [];
        foreach ($unmet as $list) {
            foreach ($list as $joined) {
                $asked[$joined->requirement->type->value.':'.($joined->requirement->document_id ?? '')] = $joined->requirement;
            }
        }
        if ($asked === []) {
            return 0;
        }
        $guardian = null;
        foreach ($asked as $requirement) {
            if ($requirement->type === RequirementType::Credential && $requirement->accepts === CredentialAccepts::Badge) {
                throw new \LogicException('A sample certification asks a badge alone, which the samples never give.');
            }
            if ($requirement->type === RequirementType::IdentityCheck && $person->id === $admin->id) {
                return null;
            }
            if ($requirement->type === RequirementType::Agreement && $guardian === null && $this->minors->isUnder18($person)) {
                $guardian = $this->guardianships->getGuardians($person)[0] ?? null;
                if ($guardian === null) {
                    return null;
                }
            }
        }
        $agreements = $this->lists->agreementsOf(array_values($asked));
        $made = 0;
        foreach ($asked as $requirement) {
            if ($requirement->type === RequirementType::Agreement) {
                $this->people->signNow($agreements[(int) $requirement->document_id], $person, $guardian);
                $made += $guardian === null ? 1 : 2;
            } elseif ($requirement->type === RequirementType::IdentityCheck) {
                $this->checks->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($admin));
                $made++;
            } else {
                $this->cards->assign($person);
                $made++;
            }
        }

        return $made;
    }
}
