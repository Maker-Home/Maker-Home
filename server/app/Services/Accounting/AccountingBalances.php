<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\Capabilities\AccountingBalance;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Integrations\AccountingExporterAbility;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutItem;
use App\Services\Integrations\PluginConnections;
use App\Support\Accounting\ClearingBalance;
use App\Support\Refusal;
use Illuminate\Database\Query\Builder;

/**
 * Each clearing account's balance, here and in the books (docs/design.md QBO-8, QBO-7): for each payment
 * company whose sales the accounting plugin posts, what the company holds and has not paid out, worked out
 * when asked from what was posted (P6): its posted payments, less its posted refunds, less what its posted
 * payouts took out of the clearing account, which is every payment and refund they carried. Beside it, the
 * books' own balance, where the plugin reads it. No verdict: a person compares the two at month end.
 */
final readonly class AccountingBalances
{
    /**
     * @param  AccountingExport  $export  The plugin, and whose sales it posts.
     * @param  AccountingPostings  $postings  What was posted.
     * @param  PluginConnections  $connections  The plugin's connection lock.
     */
    public function __construct(
        private AccountingExport $export,
        private AccountingPostings $postings,
        private PluginConnections $connections,
    ) {}

    /**
     * The balances, by the payment plugin's name, in name order.
     *
     * @return list<ClearingBalance>|Refusal None where no accounting plugin is named; a refusal with code `unavailable` where the one named is off.
     */
    public function all(): array|Refusal
    {
        $chosen = $this->export->chosen();
        if ($chosen === null) {
            return [];
        }
        if ($chosen instanceof Refusal) {
            return $chosen;
        }
        [$plugin, $exporter] = $chosen;
        $pluginKey = (int) $plugin->recordId;
        $books = [];
        if ($plugin->can(AccountingExporterAbility::ReportsBalances)) {
            $read = $this->connections->underLock($plugin, static fn (): array|Refusal => $exporter->listBalances());
            foreach (is_array($read) ? $read : [] as $balance) {
                $books[$balance->paymentPlugin] = $balance;
            }
        }
        $scope = $this->export->scope();
        $names = array_keys($scope->postsSalesFrom);
        sort($names);
        $balances = [];
        foreach ($names as $name) {
            $posted = fn (AccountingRecordType $type): Builder => $this->postings->table()->where('plugin_id', $pluginKey)->where('record_type', $type->value)->where('state', AccountingPostingState::Posted->value)->where('payment_plugin', $name);
            $currency = (string) ($posted(AccountingRecordType::Payment)->value('currency') ?? $books[$name]->currency ?? '');
            $paid = (int) $posted(AccountingRecordType::Payment)->sum('amount');
            $refunded = (int) $posted(AccountingRecordType::Refund)->sum('amount');
            $payouts = $posted(AccountingRecordType::Payout)->pluck('record_id')->all();
            $takenOut = $payouts === [] ? 0 : (int) PayoutItem::query()->whereIn('payout_id', Payout::query()->select('id')->whereIn('public_id', $payouts))
                ->whereIn('type', [PaymentSettlementItemType::Payment->value, PaymentSettlementItemType::Refund->value])->sum('amount');
            $book = $books[$name] ?? null;
            $balances[] = new ClearingBalance($name, $currency, $paid - $refunded - $takenOut, $book instanceof AccountingBalance ? $book->amount : null);
        }

        return $balances;
    }
}
