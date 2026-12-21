<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\AgreementSigner;
use App\ApiClient\CheckInToSign;
use App\ApiClient\NotCompletedBefore;

/**
 * One person on a session's roster (docs/design.md POR-12, EVT-9, EVT-10, CERT-15), as the server answers
 * their registration and their check-in: what a roster's row draws, and the ids its forms send.
 */
final readonly class RosterLine
{
    /**
     * @param  string  $registrationId  The registration's id.
     * @param  string  $name  The person's name.
     * @param  int  $guests  How many guests they bring.
     * @param  bool  $signed  Whether nothing is left for them to sign: `toSign` is empty.
     * @param  ?string  $photo  The address their photo is drawn from, at the frontend's address for pictures (PictureUrl); null where the server gives none.
     * @param  ?string  $checkInId  Their check-in; null for none.
     * @param  ?\DateTimeImmutable  $checkedInAt  When they were checked in; null while not, or while they wait to sign.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $leftEarly  Whether they left before the session ended.
     * @param  bool  $noShow  Whether they are marked a no-show.
     * @param  bool  $completed  Whether they are marked completed.
     * @param  bool  $attended  Whether they are checked in at the session.
     * @param  bool  $arrived  Whether they arrived and are not checked in: a check-in
     *                         with no moment of being checked in.
     * @param  list<string>  $earned  The certifications they earned by completing it, by name; empty for none.
     * @param  ?int  $guestsPresent  How many of their guests came, as their check-in says; null for no check-in.
     * @param  ?string  $emailHint  The address the link to sign goes to, in part; null where nothing is left to sign or no address is on record.
     * @param  bool  $guardianOnRecord  Whether the link goes to a parent or guardian on record as well.
     * @param  ?string  $personId  The person's id; null where the page made the line up.
     * @param  ?bool  $onboarded  Whether they hold every certification required to enter (MEM-22); null where
     *                            the server does not show it to this person.
     * @param  list<CheckInToSign>  $toSign  Each document the session asks to be signed that they are not
     *                                       current in now, as the server answers it, in its order, with
     *                                       who still signs it; empty where nothing is left.
     * @param  ?string  $checkInTag  The version tag of their check-in, as the list of the
     *                               session's check-ins gives it, which Late, Left early, the guests and Undo
     *                               send back; null for no check-in.
     * @param  ?string  $registrationTag  The version tag of their row of the roster, as the list of the session's
     *                                    registrations gives it, which Mark completed and its undoing send
     *                                    back; null where none is given.
     * @param  ?string  $level  The name of the pricing level they registered as, which the roster shows where the session offers several (EVT-43); null for none named.
     * @param  ?\DateTimeImmutable  $notCompletedAt  When they were marked Did not complete (EVT-10); null for not so marked.
     * @param  ?string  $completionNote  The note left with Did not complete, where the server gives it; null otherwise.
     * @param  ?NotCompletedBefore  $notCompletedBefore  The latest earlier class of the program they were marked Did not complete in, with its note, where the server gives it; null otherwise.
     * @param  ?int  $messageCount  How many messages there are about their registration (EVT-46), where the server gives it; null otherwise.
     * @param  ?int  $unreadMessageCount  How many of the person's side's messages are unread to the caller, where the server gives it; null otherwise.
     * @param  ?\DateTimeImmutable  $lastMessageAt  When the newest message was written, where the server gives it; null for none.
     * @param  ?string  $lastMessageExcerpt  The first line of the newest message, where the server gives it; null for none.
     * @param  bool  $lastMessageYours  Whether the newest message was written by the session's side: an instructor or an admin.
     */
    public function __construct(
        public string $registrationId,
        public string $name,
        public int $guests,
        public bool $signed,
        public ?string $photo,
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
        public ?string $emailHint = null,
        public bool $guardianOnRecord = false,
        public ?string $personId = null,
        public ?bool $onboarded = null,
        public array $toSign = [],
        public ?string $checkInTag = null,
        public ?string $registrationTag = null,
        public ?string $level = null,
        public ?\DateTimeImmutable $notCompletedAt = null,
        public ?string $completionNote = null,
        public ?NotCompletedBefore $notCompletedBefore = null,
        public ?int $messageCount = null,
        public ?int $unreadMessageCount = null,
        public ?\DateTimeImmutable $lastMessageAt = null,
        public ?string $lastMessageExcerpt = null,
        public bool $lastMessageYours = false,
    ) {}

    /**
     * How many people the roster holds of each pricing level, by the level's name, in the order the names
     * first stand in it (docs/design.md EVT-43), a guest counted with the level of the person who brings
     * them; a line with no level named is not counted.
     *
     * @param  list<self>  $lines  The roster.
     * @return list<array{name: string, count: int}>
     */
    public static function levelCounts(array $lines): array
    {
        $counts = [];
        foreach ($lines as $line) {
            if ($line->level !== null && $line->level !== '') {
                $counts[$line->level] = ($counts[$line->level] ?? 0) + 1 + $line->guests;
            }
        }

        return array_map(static fn (string $name, int $count): array => ['name' => $name, 'count' => $count], array_keys($counts), array_values($counts));
    }

    /**
     * Whether they arrived and wait to sign: a check-in with no moment of being
     * checked in, and something left to sign. A person who arrived with nothing left is not waiting: a
     * second check-in checks them in.
     */
    public function waiting(): bool
    {
        return $this->checkedInAt === null && $this->arrived && $this->toSign !== [];
    }

    /**
     * Each document left to sign, in the server's order, by its id and its title.
     *
     * @return list<array{documentId: string, title: string}>
     */
    public function signs(): array
    {
        return array_map(static fn (CheckInToSign $sign): array => ['documentId' => $sign->documentId, 'title' => $sign->title], $this->toSign);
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
     * The line of a person waiting to sign: "Waiting for a signature: " and each document left by its title,
     * joined by "and", each followed, for a person whose part a parent or guardian signs too, by who of
     * them still signs it: "Waiting for a signature: Liability agreement (a parent or guardian still signs) and
     * Laser safety rules". Null where nothing is left.
     */
    public function waitingLine(): ?string
    {
        if ($this->toSign === []) {
            return null;
        }
        $parts = [];
        foreach ($this->toSign as $sign) {
            $who = $this->stillSigns($sign->stillToSign, $sign->signers);
            $parts[] = $sign->title.($who === null ? '' : ' ('.$who.')');
        }

        return 'Waiting for a signature: '.self::joined($parts);
    }

    /**
     * Who still signs a document of a person whose part a parent or guardian signs too: "a parent or
     * guardian still signs", "{name} and a parent or guardian still sign" or "{name} still signs"; null
     * for an adult's, which only they sign.
     *
     * @param  list<AgreementSigner|string>  $stillToSign  Who still signs it, as the server answers it.
     * @param  list<AgreementSigner|string>  $signers  The parts it takes, as the server answers it.
     */
    private function stillSigns(array $stillToSign, array $signers): ?string
    {
        $values = static fn (array $parts): array => array_map(static fn (AgreementSigner|string $part): string => $part instanceof AgreementSigner ? $part->value : $part, $parts);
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
}
