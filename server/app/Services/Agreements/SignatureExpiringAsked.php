<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigner;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Memberships\MembershipDetails;

/**
 * Whom the hook `agreement.signatureExpiring` still tells, read again as each of its notices is sent
 * (docs/design.md AGR-10, AGR-8, NTF-4): by the one reading of whose signature runs out
 * ({@see AgreementSignatures::expiringOfEach()}), as things stand now, so nobody is told while the setting
 * `agreementsExpiringNoticesEnabled` is off, of a person no longer there or merged, of one who has signed
 * again since, one no longer current, or of a day other than the hook's, and nothing goes once the day has
 * come. It gives the notices of the hook what each fills its words with: the agreement, the day in words,
 * the version current now, whether the person is under 18, and which parts run out, the person's own and,
 * for a person under 18, a parent or guardian's.
 */
final readonly class SignatureExpiringAsked
{
    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  AgreementDocuments  $repository  Finds the agreement and its current version.
     * @param  AgreementSignatures  $signatures  Whether the person's signature still runs out, and on which day.
     * @param  MembershipDays  $days  The time now.
     * @param  SettingsReader  $settings  Whether people are told, and how many days ahead.
     * @param  SignAgainDueAsked  $signAgain  The frontend's links and the day in words, as the notices of signing again write them.
     */
    public function __construct(
        private PersonRepository $people,
        private AgreementDocuments $repository,
        private AgreementSignatures $signatures,
        private MembershipDays $days,
        private SettingsReader $settings,
        private SignAgainDueAsked $signAgain,
    ) {}

    /**
     * Whom the hook still tells, or null where nobody's signature runs out on its day now.
     *
     * @param  HookAnnouncement  $hook  The hook.
     * @return ?array{person: Person, agreement: Document, title: string, expiresOn: string, currentNumber: int, under18: bool, toSign: non-empty-list<AgreementSigner>} The title the agreement stands at, and the day in words.
     *
     * @throws \LogicException When the hook names no person, agreement or day.
     */
    public function of(HookAnnouncement $hook): ?array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so its notices have nobody to tell.");
        $documentId = $hook->ids['documentId'] ?? null;
        $day = $hook->details['expiresOn'] ?? null;
        if (! is_string($documentId) || ! is_string($day)) {
            throw new \LogicException("The hook {$hook->name->value} names no agreement or no day.");
        }
        if (! $this->settings->boolean(AgreementsSettings::EXPIRING_NOTICES_ENABLED)) {
            return null;
        }
        $person = $this->people->find($personId);
        $agreement = $this->repository->find($documentId);
        if ($person === null || $agreement === null) {
            return null;
        }
        $now = $this->days->now();
        // The days ahead a run looks at, and at least the hook's day, so the parts told are those a run finds.
        $lastDay = max($day, MembershipDetails::addDays($this->days->dayOf($now), ExpiringSignatureMoments::daysAhead($this->settings->integer(AgreementsSettings::EXPIRING_NOTICE_DAYS))));
        $expiring = $this->signatures->expiringOfEach([$person], $agreement, $now, $lastDay)[$person->id] ?? null;
        if ($expiring === null || $expiring['expiresOn'] !== $day) {
            return null;
        }

        $current = $this->repository->currentVersions([$agreement])[$agreement->id];

        return [
            'person' => $person,
            'agreement' => $agreement,
            'title' => $current->title,
            'expiresOn' => SignAgainDueAsked::day($day),
            'currentNumber' => $current->number,
            'under18' => $expiring['under18'],
            'toSign' => $expiring['toSign'],
        ];
    }

    /**
     * A link to a page of the frontend.
     *
     * @param  string  $path  The page's path, from its first slash.
     */
    public function link(string $path): string
    {
        return $this->signAgain->link($path);
    }
}
