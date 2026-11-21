<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\AgreementSigner;
use App\ApiClient\CheckInToSign;

/**
 * One person on a roster at one meeting (docs/design.md POR-12, EVT-9, EVT-10, CERT-15), as the server answers
 * their registration and their check-in there: what a roster's row draws, and the ids its forms send.
 */
final readonly class RosterLine
{
    /**
     * @param  string  $registrationId  The registration's id.
     * @param  string  $name  The person's name.
     * @param  int  $guests  How many guests they bring.
     * @param  bool  $waiverSigned  Whether they are current in the waiver, or the event asks none.
     * @param  bool  $hasPhoto  Whether the server gives their photo.
     * @param  ?string  $checkInId  Their check-in at the meeting; null for none.
     * @param  ?\DateTimeImmutable  $checkedInAt  When they were checked in there; null while not, or while the waiver waits.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $leftEarly  Whether they left before the meeting ended.
     * @param  bool  $noShow  Whether they are marked a no-show at the meeting.
     * @param  bool  $completed  Whether they are marked completed.
     * @param  bool  $attended  Whether they are checked in at any meeting of the event.
     * @param  bool  $arrived  Whether they arrived at the meeting and wait on the waiver the event asks: a
     *                         check-in there with no moment of being checked in.
     * @param  list<string>  $earned  The certifications they earned by completing it, by name; empty for none.
     * @param  ?int  $guestsPresent  How many of their guests came, as their check-in at the meeting says; null for no check-in there.
     * @param  ?string  $waiverAddressHint  The address the link to sign the waiver goes to, in part; null where the waiver is current or no address is on record.
     * @param  bool  $waiverGuardianOnRecord  Whether the link goes to a parent or guardian on record as well.
     * @param  ?string  $personId  The person's id; null where the page made the line up.
     * @param  ?bool  $onboarded  Whether they hold every certification required to enter (MEM-22); null where
     *                            the server does not show it to this person.
     * @param  ?list<AgreementSigner|string>  $waiverStillToSign  Who still signs the waiver, as the server
     *                                                            answers it: `person`, and `guardian` for a
     *                                                            person under 18; null where the event asks none.
     * @param  ?list<AgreementSigner|string>  $waiverSigners  The parts the waiver takes for the person, as the
     *                                                        server answers it: `person` alone for an adult,
     *                                                        and `guardian` beside it for a person under 18;
     *                                                        null where the event asks none.
     * @param  list<CheckInToSign>  $toSign  Each document the event asks to be signed that they are not
     *                                       current in now, as the server answers it, the waiver first
     *                                       where it is among them, then each agreement its course asks,
     *                                       with who still signs it; empty where nothing is left.
     * @param  ?string  $checkInTag  The version tag of their check-in at the meeting, as the list of the
     *                               event's check-ins gives it, which Late, Left early, the guests and Undo
     *                               send back; null for no check-in.
     * @param  ?string  $registrationTag  The version tag of their row of the roster, as the list of the event's
     *                                    registrations gives it, which Mark completed and its undoing send
     *                                    back; null where none is given.
     */
    public function __construct(
        public string $registrationId,
        public string $name,
        public int $guests,
        public bool $waiverSigned,
        public bool $hasPhoto,
        public ?string $checkInId,
        public ?\DateTimeImmutable $checkedInAt,
        public bool $late,
        public bool $leftEarly,
        public bool $noShow,
        public bool $completed,
        public bool $attended,
        public bool $arrived,
        public array $earned,
        public ?int $guestsPresent,
        public ?string $waiverAddressHint = null,
        public bool $waiverGuardianOnRecord = false,
        public ?string $personId = null,
        public ?bool $onboarded = null,
        public ?array $waiverStillToSign = null,
        public ?array $waiverSigners = null,
        public array $toSign = [],
        public ?string $checkInTag = null,
        public ?string $registrationTag = null,
    ) {}

    /**
     * Whether what is left to sign is the waiver alone, or nothing the server names: the row is then
     * worded as it always was.
     */
    public function waiverAlone(): bool
    {
        return $this->toSign === [] || (count($this->toSign) === 1 && $this->isWaiver($this->toSign[0]));
    }

    /**
     * Whether a document left to sign is the waiver: the first of `toSign` where the server says someone
     * still signs the waiver itself (`waiverStillToSign`), which it then names first. Where the class asks
     * a waiver that is not set up, the server answers no one still signing it and leaves it out of
     * `toSign`, so the first of `toSign` is then an agreement of the course and is named by its title.
     *
     * @param  CheckInToSign  $sign  One of `toSign`.
     */
    public function isWaiver(CheckInToSign $sign): bool
    {
        return ! $this->waiverSigned && ($this->waiverStillToSign ?? []) !== [] && ($this->toSign[0] ?? null)?->documentId === $sign->documentId;
    }

    /**
     * Each document left to sign, in the server's order, by its id and what a person reads of it: "the
     * waiver" for the waiver, and otherwise its title.
     *
     * @return list<array{documentId: string, title: string}>
     */
    public function signs(): array
    {
        return array_map(fn (CheckInToSign $sign): array => ['documentId' => $sign->documentId, 'title' => $this->isWaiver($sign) ? 'the waiver' : $sign->title], $this->toSign);
    }

    /**
     * What is left to sign in words: each of {@see self::signs()}, the last joined by "and".
     *
     * @param  list<string>  $titles  What a person reads of each.
     */
    public static function joined(array $titles): string
    {
        $last = array_pop($titles);

        return $titles === [] ? (string) $last : implode(', ', $titles).' and '.$last;
    }

    /**
     * The line of a person waiting to sign. Where the waiver alone is left ({@see self::waiverAlone()}),
     * the waiver's own line, as below. Where more is left, "Waiting to sign: " and each document left, by
     * {@see self::signs()}, joined by "and", each followed, for a person whose part a parent or guardian
     * signs too, by who of them still signs it: "Waiting to sign: the waiver (a parent or guardian still
     * signs) and Laser safety rules".
     */
    public function waitingLine(): string
    {
        if ($this->waiverAlone()) {
            return $this->waiverLine();
        }
        $parts = [];
        foreach ($this->toSign as $sign) {
            $who = $this->isWaiver($sign) ? $this->stillSigns($this->waiverStillToSign, $this->waiverSigners) : $this->stillSigns($sign->stillToSign, $sign->signers);
            $parts[] = ($this->isWaiver($sign) ? 'the waiver' : $sign->title).($who === null ? '' : ' ('.$who.')');
        }

        return 'Waiting to sign: '.self::joined($parts);
    }

    /**
     * Who still signs a document of a person whose part a parent or guardian signs too: "a parent or
     * guardian still signs", "{name} and a parent or guardian still sign" or "{name} still signs"; null
     * for an adult's, which only they sign.
     *
     * @param  ?list<AgreementSigner|string>  $stillToSign  Who still signs it, as the server answers it.
     * @param  ?list<AgreementSigner|string>  $signers  The parts it takes, as the server answers it.
     */
    private function stillSigns(?array $stillToSign, ?array $signers): ?string
    {
        $values = static fn (?array $parts): array => array_map(static fn (AgreementSigner|string $part): string => $part instanceof AgreementSigner ? $part->value : $part, $parts ?? []);
        $parts = $values($stillToSign);
        $guardian = in_array(AgreementSigner::Guardian->value, $parts, true);
        $person = in_array(AgreementSigner::Person->value, $parts, true);
        $takesGuardian = in_array(AgreementSigner::Guardian->value, $values($signers), true);

        return match (true) {
            $guardian && $person => $this->name.' and a parent or guardian still sign',
            $guardian => 'a parent or guardian still signs',
            $person && $takesGuardian => $this->name.' still signs',
            default => null,
        };
    }

    /**
     * The line of a person waiting on the waiver, from who still signs it of the parts it takes: "Waiting
     * on the waiver: a parent or guardian still signs" where the guardian's part alone is left, "Waiting
     * on the waiver: Sample Child and a parent or guardian still sign" where both are, "Waiting on the
     * waiver: Sample Child still signs" where the waiver takes the guardian's part and the person's own
     * alone is left, and "Waiting on the waiver" otherwise, an adult's as it always was.
     */
    private function waiverLine(): string
    {
        $who = $this->stillSigns($this->waiverStillToSign, $this->waiverSigners);

        return 'Waiting on the waiver'.($who === null ? '' : ': '.$who);
    }
}
