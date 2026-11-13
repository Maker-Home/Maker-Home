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
        if ($run->started_by_person !== null) {
            $startedBy = PublicId::fromText($run->started_by_person);
            if (! $startedBy instanceof PublicId) {
                throw new \LogicException('A run names who started it by their public id.');
            }
        }

        return new self(
            $run->publicId(),
            $view->providerId,
            $run->dry_run,
            $view->personId,
            $run->state,
            $startedBy,
            $run->started_at,
            $run->finished_at,
            array_map(ImportComparisonRow::of(...), $view->comparison),
            $run->unplaced_count,
            $run->possible_duplicate_count,
        );
    }
}
