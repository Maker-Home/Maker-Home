<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\ChildrenPendingSignIn;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportType;
use App\Models\AccessCards\AccessCard;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Refusal;

/**
 * Brings the access cards a person's record names, the first and the second (docs/design.md MIG-2, ACC-6,
 * ACC-18), through the access cards part, the one place a card is assigned and unassigned, inside the
 * transaction that placed the person. Bringing a card decides nothing about access, which is the decider's
 * alone.
 *
 * A card's number is the person's secret: it is read from the record as an {@see AccessCardNumber}, handed
 * to the access cards part, and kept nowhere else. What the run lists says only that a card was or was not
 * brought, and why, by the person's record: never the number, nor any part of it. The run keeps in memory
 * the digests of the cards its records named, and nothing else of a card, so that two records of the source
 * that name one card are told apart: the first record read is brought it, and the other is listed as a clash
 * at the source.
 *
 * Cards are brought as certifications are (CERT-12): a card assigned to this person here already is left as
 * it is; one assigned to another person here is not taken from them; one that was unassigned from this
 * person here is not assigned again, since nothing taken away here is given back; a child on a plan who has
 * never signed in is given none; and a value that is not a card number's shape is not brought. Each of these
 * is listed for an admin. Any other is assigned by the system, with the default name and the record's link
 * and field kept on the card. The import origin writes no hook (MIG-22), so the person is told nothing.
 *
 * Where a field of the record names another number than the card the import brought from it, which is still
 * assigned and was changed by nobody here, the new one is brought and, once the person holds it, that card
 * is unassigned as replaced in the same transaction, since at the source a changed number is a lost or
 * replaced card: a person holds no more than the two cards the source names by the import. Where the new
 * number is refused, the card brought before is left as it was, so the person is never left with none. A card assigned here by hand is never unassigned by a run. A card brought
 * from a field that is now empty or unreadable is left assigned and listed, for an admin to unassign where it
 * is no longer theirs. Where the card the import brought from a field was unassigned here and its number
 * assigned to the person again by hand, a new number in that field leaves that card alone and lists it.
 *
 * A dry run makes the same reads and lists the same words, and counts each card it would bring as held, but
 * assigns and unassigns nothing, so it never takes the lock every assignment takes: an admin's assign is
 * never kept waiting by a dry run's open transaction.
 */
final readonly class ImportedAccessCards
{
    /**
     * @param  AccessCards  $cards  Assigns and unassigns a card, and finds what is assigned.
     * @param  AccessCardNumbers  $numbers  The digest that tells two numbers of one card apart from two cards.
     * @param  ChildrenPendingSignIn  $children  Whether a person is a child who has never signed in.
     */
    public function __construct(
        private AccessCards $cards,
        private AccessCardNumbers $numbers,
        private ChildrenPendingSignIn $children,
    ) {}

    /**
     * Bring the cards a record names to its person, inside the caller's transaction, count each for the
     * comparison, and list what is not brought or is replaced. Say whether a card was assigned or unassigned.
     *
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  Person  $person  The person, placed.
     * @param  ImportLink  $link  The link of the person's record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $dryRun  Whether the run writes nothing: it then assigns and unassigns no card.
     */
    public function bring(ImportedPerson $imported, Person $person, ImportLink $link, ImportTally $tally, bool $dryRun = false): bool
    {
        foreach ($imported->unreadableAccessCards as $field) {
            $tally->accessCard(false);
            $tally->difference(ImportType::People->value, $imported->externalId, 'Its '.self::which($field).' access card number is not one a card can have, so it is not brought.', $person->id);
        }
        /** @var array<string, array{0: string, 1: AccessCardNumber}> $named The digest and number of each card the record names, by its field, for this call alone. */
        $named = [];
        /** @var array<string, true> $digests The digests the record names. */
        $digests = [];
        foreach ($imported->accessCards as $field => $number) {
            $digest = $this->numbers->digest($number);
            if (! isset($digests[$digest])) {
                // The same card written two ways, as with leading zeros, is one card.
                $digests[$digest] = true;
                $named[(string) $field] = [$digest, $number];
            }
        }
        $written = false;
        foreach (ImportFields::ACCESS_CARDS as $field) {
            // The card brought from the field before is read before the new one is brought, which would be the newest.
            $last = $this->cards->lastBroughtFrom($person, $link->id, $field);
            $held = false;
            if (isset($named[$field])) {
                [$digest, $number] = $named[$field];
                [$held, $assigned] = $this->bringOne($person, $number, $digest, $field, $link, $imported->externalId, $tally, $dryRun);
                $tally->accessCard($held);
                $written = $written || $assigned;
            }
            // The card brought from the field before is replaced only once the person holds the new one, in the same transaction: a new number refused leaves it as it was.
            $written = $this->replace($person, $last, $field, isset($named[$field]), $held, $digests, $imported->externalId, $tally, $dryRun) || $written;
        }

        return $written;
    }

    /**
     * Settle the card the import brought from one field of the record before: unassigned as replaced where
     * the field names another number now that the person holds, or would hold in a dry run; left as it is
     * where that number was refused, which is listed already; left and listed where the field names none.
     * Say whether it was unassigned.
     *
     * @param  Person  $person  The person.
     * @param  ?AccessCard  $last  The newest card the record brought from the field, as it was before this run brought one; null for none.
     * @param  string  $field  The import's field.
     * @param  bool  $namesOne  Whether the field names a card now.
     * @param  bool  $newHeld  Whether the person holds the card it names now, or would in a dry run.
     * @param  array<string, true>  $digests  The digests of the cards the record names now.
     * @param  string  $reference  The source's id for the record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $dryRun  Whether the run writes nothing.
     */
    private function replace(Person $person, ?AccessCard $last, string $field, bool $namesOne, bool $newHeld, array $digests, string $reference, ImportTally $tally, bool $dryRun): bool
    {
        if ($last === null || isset($digests[$last->number_digest])) {
            return false;
        }
        $which = self::which($field);
        if ($last->unassigned_at !== null) {
            if ($namesOne && $this->cards->holdsByHand($person, $last)) {
                $tally->difference(ImportType::People->value, $reference, "Its {$which} access card changed at the source. The card it named before was assigned here by hand, so it stays assigned: unassign it in the Access section of the person's page if it is no longer theirs.", $person->id);
            }

            return false;
        }
        if ($namesOne && ! $newHeld) {
            return false;
        }
        if (! $namesOne) {
            $tally->difference(ImportType::People->value, $reference, 'An access card the source brought for this record is no longer named there. It stays assigned here: unassign it in the Access section of the person\'s page if it is no longer theirs.', $person->id);

            return false;
        }
        $tally->difference(ImportType::People->value, $reference, "Its {$which} access card changed at the source, so the card the import brought from it before is unassigned here as replaced.", $person->id);
        if ($dryRun) {
            return false;
        }
        $this->cards->unassign($last);

        return true;
    }

    /**
     * Bring one card, and say whether the person holds it now, or would in a dry run, and whether it was
     * assigned in this call.
     *
     * @param  Person  $person  The person.
     * @param  AccessCardNumber  $number  The card's number.
     * @param  string  $digest  Its digest.
     * @param  string  $field  The import's field it was in.
     * @param  ImportLink  $link  The link of the person's record.
     * @param  string  $reference  The source's id for the record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $dryRun  Whether the run writes nothing.
     * @return array{0: bool, 1: bool}
     */
    private function bringOne(Person $person, AccessCardNumber $number, string $digest, string $field, ImportLink $link, string $reference, ImportTally $tally, bool $dryRun): array
    {
        $which = self::which($field);
        $namedBefore = $tally->accessCardNamed($digest);
        $assigned = $this->cards->assignedOf($number);
        if ($assigned !== null && $assigned->person_id === $person->id) {
            return [true, false];
        }
        $why = match (true) {
            $namedBefore => "Its {$which} access card is named by another record at the source too, so it is not assigned to this one: two records there name one card.",
            $assigned !== null => "Its {$which} access card is assigned to another person here, so it is not assigned to this one.",
            $this->cards->wasUnassignedFrom($person, $number) => "Its {$which} access card was unassigned from this person here, so it is not assigned again.",
            $this->children->isPendingSignIn($person) => self::childWords($which),
            default => null,
        };
        if ($why === null && $dryRun) {
            return [true, false];
        }
        if ($why === null) {
            $card = $this->cards->assign($person, $number, null, null, ActedBy::system(), $link->id, $field);
            if (! $card instanceof Refusal) {
                return [true, $card->wasRecentlyCreated];
            }
            $why = match ($card->code) {
                RefusalCode::SignInNotSetUp => self::childWords($which),
                RefusalCode::AccessCardTaken => "Its {$which} access card is assigned to another person here, so it is not assigned to this one.",
                default => "Its {$which} access card is not assigned.",
            };
        }
        $tally->difference(ImportType::People->value, $reference, $why, $person->id);

        return [false, false];
    }

    /**
     * The words for a card not given to a child on a plan who has never signed in.
     *
     * @param  string  $which  `first` or `second`.
     */
    private static function childWords(string $which): string
    {
        return "Its {$which} access card is not assigned: this person has not set up their own way to sign in yet.";
    }

    /**
     * The words for which card a field holds.
     *
     * @param  string  $field  {@see ImportFields::ACCESS_CARD} or {@see ImportFields::SECOND_ACCESS_CARD}.
     */
    private static function which(string $field): string
    {
        return $field === ImportFields::SECOND_ACCESS_CARD ? 'second' : 'first';
    }
}
