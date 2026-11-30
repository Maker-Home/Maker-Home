<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Http\Resources\Reference;
use App\Support\PublicId;

/**
 * A run with what an answer about it names (docs/design.md MIG-3, MEM-14, R73): its source's id, the id
 * of the one person it brought up to date and of the person who started it, each the person kept where
 * that record was merged into another since, its comparison in order, and how many of the records it
 * could not place have been settled since.
 */
final readonly class ImportRunView
{
    /**
     * @param  ImportRunRecord  $run  The run.
     * @param  PublicId  $pluginId  Its source's id.
     * @param  ?PublicId  $personId  The person it brought up to date; null for a whole run.
     * @param  list<ImportComparisonLine>  $comparison  Its comparison, in order; empty until it ends.
     * @param  int  $settledCount  How many of the people's records it could not place an admin has since linked by hand.
     * @param  ?PublicId  $startedByPersonId  Who started it, the person kept where they were merged since; null for a run on a schedule.
     * @param  ?Reference  $startedByIntegrationKey  The integration key that started it, where a key did; null otherwise.
     */
    public function __construct(
        public ImportRunRecord $run,
        public PublicId $pluginId,
        public ?PublicId $personId,
        public array $comparison,
        public int $settledCount = 0,
        public ?PublicId $startedByPersonId = null,
        public ?Reference $startedByIntegrationKey = null,
    ) {}
}
