<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Models\Imports\ImportComparisonRow;
use App\Models\Imports\ImportRun;
use App\Support\PublicId;

/**
 * A run with what an answer about it names (docs/design.md MIG-3): its source's id, the id of the one
 * person it brought up to date, and its comparison in order.
 */
final readonly class ImportRunView
{
    /**
     * @param  ImportRun  $run  The run.
     * @param  PublicId  $providerId  Its source's id.
     * @param  ?PublicId  $personId  The person it brought up to date; null for a whole run.
     * @param  list<ImportComparisonRow>  $comparison  Its comparison, in order; empty until it ends.
     */
    public function __construct(
        public ImportRun $run,
        public PublicId $providerId,
        public ?PublicId $personId,
        public array $comparison,
    ) {}
}
