<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Enums\Imports\ImportRunState;
use App\Support\Imports\ImportRunView;
use App\Support\PublicId;

/**
 * One run of an import and its comparison with its source, as the API gives it (docs/design.md MIG-3).
 */
final readonly class ImportRun
{
    /**
     * @param  PublicId  $id  The run's id.
     * @param  PublicId  $providerId  The import source.
     * @param  bool  $dryRun  Whether nothing was written.
     * @param  ?PublicId  $personId  Set where the run brought one person up to date (MIG-29).
     * @param  ImportRunState  $state  Where the run is.
     * @param  ?PublicId  $startedByPersonId  Who started it. Null for a run on a schedule.
     * @param  ?\DateTimeInterface  $startedAt  When it started running; null while it waits.
     * @param  ?\DateTimeInterface  $finishedAt  When it ended; null until it does.
     * @param  list<ImportComparisonRow>  $comparison  Counts and totals on both sides. Empty until the run finishes.
     * @param  int  $unplacedCount  How many records the run could not place.
     * @param  int  $possibleDuplicateCount  How many people it brought in look like someone already on record (MEM-14).
     * @param  ?string  $failure  Why the run failed, for an admin; it names no person. Null unless it failed.
     * @param  int  $madeCount  How many records it made, or a dry run would make.
     * @param  int  $changedCount  How many records it changed, or a dry run would change.
     * @param  int  $unchangedCount  How many records it found as the source has them.
     * @param  int  $refusedCount  How many records it was refused writing, such as a person who signs in here or a membership this system bills.
     * @param  int  $settledCount  How many of the people's records it could not place an admin has since linked to a person by hand.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $providerId,
        public bool $dryRun,
        public ?PublicId $personId,
        public ImportRunState $state,
        public ?PublicId $startedByPersonId,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $finishedAt,
        public array $comparison,
        public int $unplacedCount,
        public int $possibleDuplicateCount,
        public ?string $failure,
        public int $madeCount,
        public int $changedCount,
        public int $unchangedCount,
        public int $refusedCount,
        public int $settledCount,
    ) {}

    /**
     * The answer for a run as read.
     *
     * @param  ImportRunView  $view  The run with what it names.
     *
     * @throws \LogicException When the stored starter is not a public id, which only a broken row can be.
     */
    public static function of(ImportRunView $view): self
    {
        $run = $view->run;
        $startedBy = null;
        if ($run->startedByPerson !== null) {
            $startedBy = PublicId::fromText($run->startedByPerson);
            if (! $startedBy instanceof PublicId) {
                throw new \LogicException('A run names who started it by their public id.');
            }
        }

        return new self(
            $run->publicId,
            $view->providerId,
            $run->dryRun,
            $view->personId,
            $run->state,
            $startedBy,
            $run->startedAt,
            $run->finishedAt,
            array_map(ImportComparisonRow::of(...), $view->comparison),
            $run->unplacedCount,
            $run->possibleDuplicateCount,
            $run->failure,
            $run->madeCount,
            $run->changedCount,
            $run->unchangedCount,
            $run->refusedCount,
            $view->settledCount,
        );
    }
}
