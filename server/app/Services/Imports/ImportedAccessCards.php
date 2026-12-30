<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\ChildrenPendingSignIn;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportStepPlace;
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
use App\Support\Secrets\UnreadableSecret;

/**
 * Brings the access cards a person's record names, the first and the second, through the access cards part,
 * the one place a card is assigned and unassigned, inside the transaction that placed the person (MIG-2,
 * ACC-6, ACC-18).
 *
 * A card's number is the person's secret: it is read from the record as an {@see AccessCardNumber}, handed to
 * the access cards part and kept nowhere else but the run's list, where a line about a card carries the value
 * the source gives for it, and the number held here where the line is about a card assigned here, in the
 * line's differences, so that an admin can correct it at the source (ACC-6); the run keeps in memory the
 * digests of the cards its records named, and nothing else of a card, so that two records that name one card
 * are told apart, the first read brought it and the other listed as a clash at the source. Bringing a card decides nothing about access,
 * which is the decider's alone, and writes no hook (MIG-22). A card assigned to this person already is left,
 * one assigned to another person is not taken from them, one unassigned from this person here is not assigned
 * again, since nothing taken away here is given back, a child on a plan who has never signed in is given none,
 * and a value that is not a card number's shape is not brought, each listed for an admin; any other is
 * assigned by the system, with the default name and the record's link and field kept on the card. A new
 * number in a field replaces the card the import brought from it, once the person holds the new one, in the
 * same transaction, since at the source a changed number is a lost or replaced card, so a person holds no more
 * than the two cards the source names by the import; a refused new number leaves the card brought before, so
 * the person is never left with none, a card assigned here by hand is never unassigned by a run, a card from a
 * field now empty or unreadable is left assigned and listed, and a card unassigned here and assigned again by
 * hand is left alone by a new number in its field, listed. A dry run reads, lists and counts as a real run
 * would, but assigns and unassigns nothing, so it never takes the lock every assignment takes and an admin's
 * assign is never kept waiting by it.
 */
final readonly class ImportedAccessCards
{
    /** The step of a card the import leaves assigned that may not be the person's now. */
    private const string UNASSIGN_IT = "Unassign it in the Access section of the person's page if it is no longer theirs";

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
     * @param  string  $sourceName  The source's name, where a number is corrected.
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  Person  $person  The person, placed.
     * @param  ImportLink  $link  The link of the person's record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $dryRun  Whether the run writes nothing: it then assigns and unassigns no card.
     */
    public function bring(string $sourceName, ImportedPerson $imported, Person $person, ImportLink $link, ImportTally $tally, bool $dryRun = false): bool
    {
        foreach ($imported->unreadableAccessCards as $field => $value) {
            $tally->accessCard(false);
            $tally->difference(ImportType::People->value, $imported->externalId, 'Their '.self::which((string) $field).' access card field at the source does not hold a card number, so no card is brought from it. A card number is letters and digits only, or a facility code and a card number joined by a dash.', $person->id, PeopleImport::personLine("Correct the number at {$sourceName}", ImportStepPlace::Source, self::value((string) $field, $value, null)));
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
            $written = $this->replace($person, $last, $field, $named[$field][1] ?? null, $held, $digests, $imported->externalId, $tally, $dryRun) || $written;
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
     * @param  ?AccessCardNumber  $now  The number the field names now; null for none.
     * @param  bool  $newHeld  Whether the person holds the card it names now, or would in a dry run.
     * @param  array<string, true>  $digests  The digests of the cards the record names now.
     * @param  string  $reference  The source's id for the record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $dryRun  Whether the run writes nothing.
     */
    private function replace(Person $person, ?AccessCard $last, string $field, ?AccessCardNumber $now, bool $newHeld, array $digests, string $reference, ImportTally $tally, bool $dryRun): bool
    {
        if ($last === null || isset($digests[$last->number_digest])) {
            return false;
        }
        $which = self::which($field);
        if ($last->unassigned_at !== null) {
            if ($now !== null && $this->cards->holdsByHand($person, $last)) {
                $tally->difference(ImportType::People->value, $reference, "Their {$which} access card changed at the source. The card it named before was assigned here by hand, so it stays assigned.", $person->id, PeopleImport::personLine(self::UNASSIGN_IT, ImportStepPlace::Here, self::value($field, $now->text(), $this->numberHere($last))));
            }

            return false;
        }
        if ($now !== null && ! $newHeld) {
            return false;
        }
        if ($now === null) {
            $tally->difference(ImportType::People->value, $reference, 'The source no longer names an access card the import brought for them. It stays assigned here.', $person->id, PeopleImport::personLine(self::UNASSIGN_IT, ImportStepPlace::Here, self::value($field, null, $this->numberHere($last))));

            return false;
        }
        $tally->difference(ImportType::People->value, $reference, "Their {$which} access card changed at the source, so the card the import brought from it before is unassigned here as replaced.", $person->id, PeopleImport::personLine(SessionImport::NOTHING_TO_DO, null, self::value($field, $now->text(), $this->numberHere($last))));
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
            $namedBefore => "Another record at the source names their {$which} access card too, so it is not assigned to them. Two records there name one card.",
            $assigned !== null => "Their {$which} access card is assigned to another person here, so it is not assigned to them.",
            $this->cards->wasUnassignedFrom($person, $number) => "Their {$which} access card was unassigned from them here, so it is not assigned again.",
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
                RefusalCode::AccessCardTaken => "Their {$which} access card is assigned to another person here, so it is not assigned to them.",
                default => "Their {$which} access card is not assigned.",
            };
        }
        $tally->difference(ImportType::People->value, $reference, $why, $person->id, PeopleImport::personLine("Look at the card in the Access section of the person's page", ImportStepPlace::Here, self::value($field, $number->text(), null)));

        return [false, false];
    }

    /**
     * The words for a card not given to a child on a plan who has never signed in.
     *
     * @param  string  $which  `first` or `second`.
     */
    private static function childWords(string $which): string
    {
        return "Their {$which} access card is not assigned: they have not set up their own way to sign in yet.";
    }

    /**
     * The difference a line about a card carries: the value the source gives for the card and the number
     * held here, so that an admin can correct it at the source (ACC-6).
     *
     * @param  string  $field  The import's field.
     * @param  ?string  $source  The value as the source gives it; null where it gives none.
     * @param  ?string  $here  The number held here; null where the line is about no card assigned here.
     * @return list<array{field: string, source: ?string, here: ?string}>
     */
    private static function value(string $field, #[\SensitiveParameter] ?string $source, #[\SensitiveParameter] ?string $here): array
    {
        return [['field' => $field, 'source' => $source, 'here' => $here]];
    }

    /**
     * The number of a card assigned here, for a line about it; null where this process cannot read it.
     *
     * @param  AccessCard  $card  The card.
     */
    private function numberHere(AccessCard $card): ?string
    {
        try {
            return $this->numbers->numberOf($card)->text();
        } catch (UnreadableSecret) {
            return null;
        }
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
