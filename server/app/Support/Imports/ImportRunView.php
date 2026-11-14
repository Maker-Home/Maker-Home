<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Support\PublicId;

/**
 * A run with what an answer about it names (docs/design.md MIG-3): its source's id, the id of the one
 * person it brought up to date, its comparison in order, and how many of the records it could not place
 * have been settled since.
 */
final readonly class ImportRunView
{
    /**
     * @param  ImportRunRecord  $run  The run.
     * @param  PublicId  $providerId  Its source's id.
     * @param  ?PublicId  $personId  The person it brought up to date; null for a whole run.
     * @param  list<ImportComparisonLine>  $comparison  Its comparison, in order; empty until it ends.
     * @param  int  $settledCount  How many of the people's records it could not place an admin has since linked by hand.
     */
    public function __construct(
        public ImportRunRecord $run,
        public PublicId $providerId,
        public ?PublicId $personId,
        public array $comparison,
        public int $settledCount = 0,
    ) {}
}
