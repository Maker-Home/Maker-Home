<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\People\PersonRepository;
use App\Enums\Agreements\AgreementSigner;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\Hooks\HookAnnouncement;

/**
 * Who the hook `agreement.signAgainDue` still asks, read again as each of its notices is sent
 * (docs/design.md AGR-3, AGR-8, NTF-4): by the one reading of who is asked
 * ({@see AgreementSignatures::askedToSignAgain()}), as things stand now, so nobody is told of a person no
 * longer there, of one who has signed the version since, one no longer current, or of a day other than
 * the hook's, and nothing goes once the day has come. It gives the notices of the hook what each fills
 * its words with: the agreement, the day in words, the version current now, whether the person is under
 * 18, and which parts are still to sign again, the person's own and, for a person under 18, a parent or
 * guardian's.
 */
final readonly class SignAgainDueAsked
{
    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  AgreementDocuments  $repository  Finds the agreement and its current version.
     * @param  AgreementSignatures  $signatures  Whether the person is still asked, and by which day.
     * @param  MembershipDays  $days  The time now.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private PersonRepository $people,
        private AgreementDocuments $repository,
        private AgreementSignatures $signatures,
        private MembershipDays $days,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * Whom the hook still asks, or null where nobody is asked by its day now.
     *
     * @param  HookAnnouncement  $hook  The hook.
     * @return ?array{person: Person, agreement: Document, title: string, signAgainBy: string, currentNumber: int, under18: bool, toSignAgain: non-empty-list<AgreementSigner>} The title the agreement stands at, and the day in words.
     *
     * @throws \LogicException When the hook names no person, agreement or day.
     */
    public function of(HookAnnouncement $hook): ?array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so its notices have nobody to tell.");
        $documentId = $hook->ids['documentId'] ?? null;
        $day = $hook->details['signAgainBy'] ?? null;
        if (! is_string($documentId) || ! is_string($day)) {
            throw new \LogicException("The hook {$hook->name->value} names no agreement or no day.");
        }
        $person = $this->people->find($personId);
        $agreement = $this->repository->find($documentId);
        if ($person === null || $agreement === null) {
            return null;
        }
        $asked = $this->signatures->askedToSignAgain([$person], $agreement, $this->days->now())[$person->id] ?? null;
        if ($asked === null || $asked['signAgainBy'] !== $day) {
            return null;
        }

        $current = $this->repository->currentVersions([$agreement])[$agreement->id];

        return [
            'person' => $person,
            'agreement' => $agreement,
            'title' => $current->title,
            'signAgainBy' => self::day($day),
            'currentNumber' => $current->number,
            'under18' => $asked['under18'],
            'toSignAgain' => $asked['toSignAgain'],
        ];
    }

    /**
     * A link to a page of the frontend.
     *
     * @param  string  $path  The page's path, from its first slash.
     */
    public function link(string $path): string
    {
        return FrontendLinks::of($this->frontendHome)->to($path);
    }

    /**
     * A day in words, as every notice of the part writes it.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public static function day(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($date === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $date->format(self::DAY_WORDS);
    }
}
