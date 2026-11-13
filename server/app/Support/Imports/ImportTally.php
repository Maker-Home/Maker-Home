<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportKind;
use App\Enums\Memberships\Standing;

/**
 * What one run has done so far (docs/design.md MIG-3): how many records came to each outcome, what it
 * could not place and why, how many people it made look like someone on record, every source id it read
 * of each kind, the households its people named, and what the comparison needs of each membership. It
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

    /** @var array<string, list<array{outsideId: string, personId: int, payer: bool}>> Each household's people, by the source's id for it. */
    private array $households = [];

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
     * Note a person placed in a household the source names.
     *
     * @param  string  $householdReference  The source's id for the household.
     * @param  string  $outsideId  The source's id for the person.
     * @param  int  $personId  The person's row key here.
     * @param  bool  $payer  Whether the source names them as its payer.
     */
    public function household(string $householdReference, string $outsideId, int $personId, bool $payer): void
    {
        $this->households[$householdReference][] = ['outsideId' => $outsideId, 'personId' => $personId, 'payer' => $payer];
    }

    /**
     * Every household the people read named, with its people, in the order met.
     *
     * @return array<string, list<array{outsideId: string, personId: int, payer: bool}>>
     */
    public function households(): array
    {
        return $this->households;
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
