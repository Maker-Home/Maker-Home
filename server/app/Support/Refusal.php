<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Support\Memberships\Money;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * The one envelope for an expected no (docs/codingStandards.md, Answers, failures and guards).
 *
 * A function that can refuse declares it in its return type (`true|Refusal`, `Membership|Refusal`) and
 * returns one of these; it never throws for an answer the caller should expect. The `code` is the
 * stable string the API returns unchanged. The `message` is for the person. The `devMessage` leaves
 * the server too, so it is written for a stranger: it never says whether another record exists and
 * never carries a query, a path or a secret (API-3). `fields` names, for each input field at fault,
 * what is wrong with it. A refusal for a missing permission names that permission in a field of its own,
 * so a screen can say which one was missing (PRM-8, R238); no other refusal carries one. A refusal that a
 * record is for a set of people the caller is not in names that set the same way (CNT-2, R168), and one
 * that a class asks certifications the person does not hold names those (CERT-5), and one that a person does
 * not meet the requirements of certifications names those, each with what is missing (CERT-15); one that a
 * class's attendance is not submitted for want of such requirements names the registrations, each with its
 * person, that the caller is given (CERT-15). One that a person is
 * checked in already carries the check-in as it stands (EVT-9), and one that a class has a request to move
 * or cancel it waiting already carries that request, by its id and type (EVT-11). One that a person whose
 * code was scanned is not registered says whether a seat is free, and one that a scanned code is not
 * taken says why (POR-12). One that what a call would charge is not the amount its caller was shown
 * carries that total (EVT-40, PAY-16). One that a person is blocked from registering
 * carries when the block ends (EVT-21). One that a session is begun too early carries when it is taken
 * (EVT-9).
 */
final readonly class Refusal
{
    /**
     * @param  RefusalCode  $code  The code of this refusal.
     * @param  string  $message  What the person is told.
     * @param  string  $devMessage  What the developer who called is told.
     * @param  array<string, string>  $fields  Input field name to what is wrong with it.
     * @param  Permission|string|null  $permission  The permission that was missing, for the code `permissionMissing`
     *                                              alone: a case, or the key a route's form worked out that is none.
     * @param  ?PeopleSetChoice  $audience  The set of people the record is for, for the code `audienceExcludes` alone.
     * @param  list<array{id: string, name: string}|array{id: string, name: string, unmetRequirements: list<array{type: string, document: ?array{id: string, title: string, mustBeSigned: bool}, accepts: ?string}>}>  $certifications  The certifications the person does not hold, each by its id and name, for the code `certificationRequired`; or those whose requirements the person does not meet, each with what is missing, for the code `requirementsNotMet`; for no other code.
     * @param  array<string, mixed>  $checkIn  The check-in as its answer writes it, for the code `alreadyCheckedIn` alone; empty for none.
     * @param  list<array{id: string, sessionId: string, sessionTitle: string, startsOn: string, link: string}>  $linked  The registrations linked to the one asked of, which its cancel would cancel with it, for the code `cancelsLinked` alone.
     * @param  array{}|array{id: string, type: string}  $changeRequest  The request waiting, for the code `changeRequestPending` alone; empty for none.
     * @param  ?bool  $seatFree  Whether a seat is free to register for, for the code `notRegistered` alone, which always carries it.
     * @param  ?CredentialNotAcceptedReason  $reason  Why a scanned code is not taken, for the code `credentialNotAccepted` alone, which always carries it.
     * @param  list<array{id: string, person: array{id: string, name: string}}>  $registrations  The registrations marked completed whose person does not meet a requirement of a certification the class's program grants, each by its id and with its person by id and name, that the caller is given, for the code `requirementsNotMet` alone.
     * @param  ?Money  $total  What the call would charge, tax included, for the code `priceChanged` alone, which always carries it.
     * @param  ?\DateTimeImmutable  $blockedUntil  When what keeps the person from registering ends, for the code `registrationBlocked` alone; null where it holds until lifted.
     * @param  ?\DateTimeImmutable  $opensAt  From when the session is begun without a word, for the code `tooEarly` alone, which always carries it.
     *
     * @throws \InvalidArgumentException When a permission, a set, a certification, a check-in, a linked registration, a request, a seat, a reason, a total, a block's end or an opening is named on a refusal of any other code, or a refusal of one of the four codes that always carry theirs lacks it.
     */
    public function __construct(
        public RefusalCode $code,
        public string $message,
        public string $devMessage,
        public array $fields = [],
        public Permission|string|null $permission = null,
        public ?PeopleSetChoice $audience = null,
        public array $certifications = [],
        public array $checkIn = [],
        public array $linked = [],
        public array $changeRequest = [],
        public ?bool $seatFree = null,
        public ?CredentialNotAcceptedReason $reason = null,
        public array $registrations = [],
        public ?Money $total = null,
        public ?\DateTimeImmutable $blockedUntil = null,
        public ?\DateTimeImmutable $opensAt = null,
    ) {
        if ($permission !== null && $code !== RefusalCode::PermissionMissing) {
            throw new \InvalidArgumentException('Only a refusal for a missing permission names a permission.');
        }
        if ($audience !== null && $code !== RefusalCode::AudienceExcludes) {
            throw new \InvalidArgumentException('Only a refusal that a record is for a set of people names the set.');
        }
        if ($certifications !== [] && ! in_array($code, [RefusalCode::CertificationRequired, RefusalCode::RequirementsNotMet], true)) {
            throw new \InvalidArgumentException('Only a refusal that a certification is required or that requirements are not met names certifications.');
        }
        if ($registrations !== [] && $code !== RefusalCode::RequirementsNotMet) {
            throw new \InvalidArgumentException('Only a refusal that requirements are not met names registrations.');
        }
        if ($checkIn !== [] && $code !== RefusalCode::AlreadyCheckedIn) {
            throw new \InvalidArgumentException('Only a refusal that a person is checked in already carries a check-in.');
        }
        if ($linked !== [] && $code !== RefusalCode::CancelsLinked) {
            throw new \InvalidArgumentException('Only a refusal that a cancel would cancel linked registrations names them.');
        }
        if ($changeRequest !== [] && $code !== RefusalCode::ChangeRequestPending) {
            throw new \InvalidArgumentException('Only a refusal that a request is waiting already carries a request.');
        }
        if (($seatFree !== null) !== ($code === RefusalCode::NotRegistered)) {
            throw new \InvalidArgumentException('A refusal that a person is not registered, and no other, says whether a seat is free.');
        }
        if (($reason !== null) !== ($code === RefusalCode::CredentialNotAccepted)) {
            throw new \InvalidArgumentException('A refusal that a scanned code is not taken, and no other, says why.');
        }
        if (($total !== null) !== ($code === RefusalCode::PriceChanged)) {
            throw new \InvalidArgumentException('A refusal that the price is not the one shown, and no other, carries the total.');
        }
        if ($blockedUntil !== null && $code !== RefusalCode::RegistrationBlocked) {
            throw new \InvalidArgumentException('Only a refusal that a person is blocked from registering carries when it ends.');
        }
        if (($opensAt !== null) !== ($code === RefusalCode::TooEarly)) {
            throw new \InvalidArgumentException('A refusal that an event is begun too early, and no other, carries when it is taken.');
        }
    }

    /**
     * The code as the API writes it.
     */
    public function codeText(): string
    {
        return $this->code->value;
    }

    /**
     * The type of refusal, from the code.
     */
    public function type(): RefusalType
    {
        return $this->code->type();
    }
}
