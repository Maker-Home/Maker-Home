<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Access\AccessAgreements;
use App\Contracts\Agreements\Agreements;
use App\Enums\Access\WaiverStatus;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;

/**
 * The waiver as the access part reads it (docs/design.md AGR-3, AGR-4, AGR-8, ACC-2 step 5): the agreement
 * registration reads as the waiver ({@see RegistrationChecks::waiverAgreement()}), and whether a person is
 * current in it at a moment, as the agreements part answers it. It decides nothing, which
 * {@see AccessDecision} does, and writes nothing.
 */
final readonly class RegistrationWaiverReader implements AccessAgreements
{
    /**
     * @param  RegistrationChecks  $checks  Which agreement is the waiver.
     * @param  Agreements  $agreements  Whether a person is current in it.
     */
    public function __construct(
        private RegistrationChecks $checks,
        private Agreements $agreements,
    ) {}

    /**
     * Where a person stands in the waiver at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function waiverOf(Person $person, \DateTimeImmutable $at): WaiverStatus
    {
        $waiver = $this->checks->waiverAgreement();
        if ($waiver === null) {
            return WaiverStatus::NotSetUp;
        }

        return $this->agreements->isCurrent($person, $waiver, $at) ? WaiverStatus::Current : WaiverStatus::NotCurrent;
    }
}
