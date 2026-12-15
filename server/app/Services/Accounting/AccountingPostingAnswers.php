<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Http\Resources\AccountingPostings\AccountingPayeeLine;
use App\Http\Resources\AccountingPostings\AccountingPosting;
use App\Services\Integrations\PluginRegistry;
use App\Support\Accounting\AccountingPostingRow;

/**
 * The answers for postings to the books (docs/design.md PAY-15, QBO-3, QBO-6): each with its person and the
 * customer or vendor it posts to, read together for all of them.
 */
final readonly class AccountingPostingAnswers
{
    /**
     * @param  AccountingPostings  $postings  The people and the books' ids.
     * @param  PluginRegistry  $registry  The plugins' names.
     */
    public function __construct(
        private AccountingPostings $postings,
        private PluginRegistry $registry,
    ) {}

    /**
     * The answer for each posting, in their order.
     *
     * @param  list<AccountingPostingRow>  $rows  The postings.
     * @return list<AccountingPosting>
     */
    public function of(array $rows): array
    {
        $people = $this->postings->peopleOf($rows);
        $payees = $this->postings->payeesOfPostings($rows);
        $names = [];
        if ($payees !== []) {
            foreach ($this->registry->installed() as $plugin) {
                if ($plugin->recordId !== null) {
                    $names[$plugin->recordId] = $plugin->name();
                }
            }
        }

        return array_map(static function (AccountingPostingRow $row) use ($people, $payees, $names): AccountingPosting {
            $payee = $payees[$row->key] ?? null;
            $line = $payee === null ? null : new AccountingPayeeLine($names[$payee['pluginKey']] ?? '', $payee['type'], $payee['reference'], $payee['name']);

            return AccountingPosting::of($row, $row->personKey === null ? null : ($people[$row->personKey] ?? null), $line);
        }, $rows);
    }

    /**
     * The answer for one posting.
     *
     * @param  AccountingPostingRow  $row  The posting.
     */
    public function one(AccountingPostingRow $row): AccountingPosting
    {
        return $this->of([$row])[0];
    }
}
