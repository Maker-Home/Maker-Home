<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportKind;
use App\Enums\Memberships\Standing;

/**
 * What one run has done so far (docs/design.md MIG-3): how many records came to each outcome, what it
 * could not place and why, with the differences it found in records it did place, how many people it
 * made look like someone on record, every source id it read of each kind, the household the source puts
 * each person placed in, or none, the chat accounts its people carried, and what the comparison needs of
 * each membership. It
 * is kept in memory for the run and written to the run's rows as the run ends, so a dry run, whose work
 * is undone, still reports it whole.
 */
final class ImportTally
{
    /** The kind a household is listed under when it cannot be placed. */
    public const string HOUSEHOLD_KIND = 'households';

    /** @var array<string, int> Each outcome's count, by its value. */
    private array $outcomes = [];

    /** @var list<array{kind: string, reference: string, reason: string}> What could not be placed. */
    private array $unplaced = [];

    /** How many people made look like someone already on record. */
    public int $possibleDuplicates = 0;

    /** @var array<string, list<string>> The source ids read, by the kind's value. */
    private array $read = [];

    /** @var list<array{outsideId: string, personId: int, householdRef: ?string, payer: bool}> Each person placed, with the household the source puts them in. */
    private array $placed = [];

    /** How many people placed carried a chat account, and how many of them were left tied to it. */
    private int $chatAccountsRead = 0;

    private int $chatAccountsTied = 0;

    /** @var list<array{planId: ?int, membershipId: ?int, standing: ?Standing}> Each membership read. */
    private array $memberships = [];

    /**
     * Count one record's outcome. An unplaced record is counted by {@see unplaced()}.
     *
     * @param  ImportOutcome  $outcome  What was done with it.
     */
    public function count(ImportOutcome $outcome): void
    {
        $this->outcomes[$outcome->value] = ($this->outcomes[$outcome->value] ?? 0) + 1;
    }

    /**
     * How many records came to an outcome.
     *
     * @param  ImportOutcome  $outcome  The outcome.
     */
    public function counted(ImportOutcome $outcome): int
    {
        return $this->outcomes[$outcome->value] ?? 0;
    }

    /**
     * List a record that could not be placed, and count it.
     *
     * @param  string  $kind  Its kind at the source.
     * @param  string  $reference  The source's reference for it.
     * @param  string  $reason  Why, for an admin.
     */
    public function unplaced(string $kind, string $reference, string $reason): void
    {
        $this->unplaced[] = ['kind' => $kind, 'reference' => $reference, 'reason' => $reason];
        $this->count(ImportOutcome::Unplaced);
    }

    /**
     * What could not be placed, in the order it was met.
     *
     * @return list<array{kind: string, reference: string, reason: string}>
     */
    public function unplacedRecords(): array
    {
        return $this->unplaced;
    }

    /**
     * Note a source id read.
     *
     * @param  ImportKind  $kind  Its kind.
     * @param  string  $outsideId  The source's id.
     */
    public function read(ImportKind $kind, string $outsideId): void
    {
        $this->read[$kind->value][] = $outsideId;
    }

    /**
     * Every source id read of a kind.
     *
     * @param  ImportKind  $kind  The kind.
     * @return list<string>
     */
    public function readOf(ImportKind $kind): array
    {
        return $this->read[$kind->value] ?? [];
    }

    /**
     * List a difference found in a record that was placed, beside the records not placed; it counts no
     * outcome, since the record's own is counted.
     *
     * @param  string  $kind  Its kind at the source.
     * @param  string  $reference  The source's reference for it.
     * @param  string  $reason  What differs, for an admin.
     */
    public function difference(string $kind, string $reference, string $reason): void
    {
        $this->unplaced[] = ['kind' => $kind, 'reference' => $reference, 'reason' => $reason];
    }

    /**
     * Note a person placed, with the household the source puts them in.
     *
     * @param  ?string  $householdReference  The source's id for the household; null when it puts them in none.
     * @param  string  $outsideId  The source's id for the person.
     * @param  int  $personId  The person's row key here.
     * @param  bool  $payer  Whether the source names them as its payer.
     */
    public function household(?string $householdReference, string $outsideId, int $personId, bool $payer): void
    {
        $this->placed[] = ['outsideId' => $outsideId, 'personId' => $personId, 'householdRef' => $householdReference, 'payer' => $payer];
    }

    /**
     * Every person placed, in the order met, with the household the source puts them in.
     *
     * @return list<array{outsideId: string, personId: int, householdRef: ?string, payer: bool}>
     */
    public function placedPeople(): array
    {
        return $this->placed;
    }

    /**
     * Every household the people read named, with its people, in the order met.
     *
     * @return array<string, list<array{outsideId: string, personId: int, payer: bool}>>
     */
    public function households(): array
    {
        $households = [];
        foreach ($this->placed as $person) {
            if ($person['householdRef'] !== null) {
                $households[$person['householdRef']][] = ['outsideId' => $person['outsideId'], 'personId' => $person['personId'], 'payer' => $person['payer']];
            }
        }

        return $households;
    }

    /**
     * Note a chat account a person placed carried.
     *
     * @param  bool  $tied  Whether the person is tied to it here after the run.
     */
    public function chatAccount(bool $tied): void
    {
        $this->chatAccountsRead++;
        $this->chatAccountsTied += $tied ? 1 : 0;
    }

    /**
     * How many chat accounts the people placed carried, and how many of them they are tied to here.
     *
     * @return array{read: int, tied: int}
     */
    public function chatAccounts(): array
    {
        return ['read' => $this->chatAccountsRead, 'tied' => $this->chatAccountsTied];
    }

    /**
     * Note a membership read, for the comparison.
     *
     * @param  ?int  $planId  The plan here its plan maps to; null when none does.
     * @param  ?int  $membershipId  The membership here it is linked to after the run; null when none.
     * @param  ?Standing  $standing  The standing the source gives it.
     */
    public function membership(?int $planId, ?int $membershipId, ?Standing $standing): void
    {
        $this->memberships[] = ['planId' => $planId, 'membershipId' => $membershipId, 'standing' => $standing];
    }

    /**
     * Every membership read.
     *
     * @return list<array{planId: ?int, membershipId: ?int, standing: ?Standing}>
     */
    public function memberships(): array
    {
        return $this->memberships;
    }
}
