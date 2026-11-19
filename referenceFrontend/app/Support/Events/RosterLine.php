<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\AgreementSigner;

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
    ) {}

    /**
     * The line of a person waiting on the waiver, from who still signs it of the parts it takes: "Waiting
     * on the waiver: a parent or guardian still signs" where the guardian's part alone is left, "Waiting
     * on the waiver: Sample Child and a parent or guardian still sign" where both are, "Waiting on the
     * waiver: Sample Child still signs" where the waiver takes the guardian's part and the person's own
     * alone is left, and "Waiting on the waiver" otherwise, an adult's as it always was.
     */
    public function waitingLine(): string
    {
        $values = static fn (?array $parts): array => array_map(static fn (AgreementSigner|string $part): string => $part instanceof AgreementSigner ? $part->value : $part, $parts ?? []);
        $parts = $values($this->waiverStillToSign);
        $guardian = in_array(AgreementSigner::Guardian->value, $parts, true);
        $person = in_array(AgreementSigner::Person->value, $parts, true);
        $takesGuardian = in_array(AgreementSigner::Guardian->value, $values($this->waiverSigners), true);

        return match (true) {
            $guardian && $person => 'Waiting on the waiver: '.$this->name.' and a parent or guardian still sign',
            $guardian => 'Waiting on the waiver: a parent or guardian still signs',
            $person && $takesGuardian => 'Waiting on the waiver: '.$this->name.' still signs',
            default => 'Waiting on the waiver',
        };
    }
}
