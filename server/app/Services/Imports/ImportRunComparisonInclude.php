<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Imports\ImportRunInclude;
use App\Http\Resources\Imports\ImportComparisonRow;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;

/**
 * A run's comparison with its source as an include of its read (API-25, MIG-3): the first page of the list of its
 * rows, what is counted on both sides, in the comparison's order, fifty to a page, which listImportRunComparisonRows
 * goes on from. Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class ImportRunComparisonInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 1;

    /**
     * @param  ImportRuns  $runs  The runs.
     */
    public function __construct(
        private ImportRuns $runs,
    ) {}

    /**
     * One page of the run's comparison rows, in the comparison's order.
     *
     * @return Page<ImportComparisonRow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(ImportRunRecord $run, PageRequest $page): Page|Refusal
    {
        return $this->runs->comparisonPage($run, $page);
    }

    /**
     * Its name: comparison.
     */
    #[\Override]
    public function name(): ImportRunInclude
    {
        return ImportRunInclude::Comparison;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemImportRunView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: a run is no person's record.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page of rows. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listImportRunComparisonRows';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the run's comparison rows, with the list's total.
     *
     * @param  object  $record  The run, a {@see ImportRunRecord}.
     * @return Page<ImportComparisonRow>|Refusal
     *
     * @throws \LogicException When the record is not a run.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof ImportRunRecord) {
            throw new \LogicException('The comparison rows are an include of a run.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
