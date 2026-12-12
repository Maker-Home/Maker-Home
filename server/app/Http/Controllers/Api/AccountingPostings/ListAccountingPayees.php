<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Enums\Accounting\AccountingPayeeType;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\AccountingPostings\AccountingPayeeLine;
use App\Models\People\Person;
use App\Services\Accounting\AccountingPostings;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the books' ids for a person (docs/design.md QBO-3, QBO-4): their customer and their vendor at each
 * accounting plugin, which the person's page shows. A handful at most, held whole and paged by the shared
 * pager, the oldest first.
 */
final readonly class ListAccountingPayees
{
    /**
     * @param  AccountingPostings  $postings  The ids kept.
     * @param  PluginRegistry  $registry  The plugins' names.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private AccountingPostings $postings,
        private PluginRegistry $registry,
        private CursorPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path names.
     * @return Page<AccountingPayeeLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $names = [];
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId !== null) {
                $names[$plugin->recordId] = $plugin->name();
            }
        }
        $lines = [];
        foreach ($this->postings->payeesOfPerson($personId->id) as $row) {
            $lines[] = new AccountingPayeeLine($names[(int) $row->plugin_id] ?? '', AccountingPayeeType::from((string) $row->type), (string) $row->reference, (string) $row->name);
        }
        $sliced = $this->pager->slice($lines, $request->page(), static fn (AccountingPayeeLine $line): string => $line->plugin.':'.$line->type->value, boundTo: 'accountingPayees:'.$personId->public_id);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced;
    }
}
