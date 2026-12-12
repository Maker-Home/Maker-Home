<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\Capabilities\AccountingFeedEntry;
use App\Enums\Integrations\AccountingExporterAbility;
use App\Enums\Integrations\Capability;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\ReadIn\ReconciliationDifferenceType;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Services\Integrations\PluginConnections;
use App\Services\Integrations\PluginRegistry;
use App\Support\Memberships\Money;
use App\Support\ReadIn\ReconciliationDifference;
use App\Support\Reports\ReportQuery;

/**
 * The differences between the ledger and what a payment company's own connection wrote in the books
 * (docs/design.md QBO-9, PAY-14), for each payment company that is on and whose sales the accounting plugin
 * does not post. Each entry the plugin reads from the company's clearing account over the period is matched
 * to a payment of that company here by its reference and amount, else by its day and amount where exactly one
 * pairs; what is left on either side is a difference. Read when the report is run, nothing stored (P6). Only
 * payments are matched: a refund entry of the books matches nothing here and is named.
 */
final readonly class AccountingFeedDifferences
{
    /**
     * @param  AccountingExport  $export  The accounting plugin, and whose sales it posts.
     * @param  PluginRegistry  $registry  The payment plugins that are on.
     * @param  PluginConnections  $connections  The plugin's connection lock.
     */
    public function __construct(
        private AccountingExport $export,
        private PluginRegistry $registry,
        private PluginConnections $connections,
    ) {}

    /**
     * The differences of the period, the plugin the query keeps to alone where it names one.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<ReconciliationDifference>
     */
    public function differences(ReportQuery $query): array
    {
        $chosen = $this->export->chosen();
        if (! is_array($chosen) || ! $chosen[0]->can(AccountingExporterAbility::ReconcilesFeed)) {
            return [];
        }
        [$plugin, $exporter] = $chosen;
        $posted = $this->export->scope()->postsSalesFrom;
        $only = $query->parameter('pluginId');
        $differences = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $provider) {
            if (isset($posted[$provider->name()]) || ($only !== null && $only !== $provider->id->value)) {
                continue;
            }
            $feed = $this->connections->underLock($plugin, static fn (): mixed => $exporter->listFeed($provider->name(), $query->from, $query->to));
            if (! is_array($feed)) {
                continue;
            }
            $differences = [...$differences, ...self::matched($provider->name(), $provider->id->value, $feed, $query)];
        }

        return $differences;
    }

    /**
     * Match one company's entries to its payments of the period.
     *
     * @param  string  $name  The payment plugin's name.
     * @param  string  $publicId  Its public id.
     * @param  list<AccountingFeedEntry>  $feed  Its entries in the books.
     * @param  ReportQuery  $query  The period.
     * @return list<ReconciliationDifference>
     */
    private static function matched(string $name, string $publicId, array $feed, ReportQuery $query): array
    {
        $payments = Payment::query()->where('plugin', $publicId)->where('method', LedgerPaymentMethod::Plugin->value)
            ->whereBetween('received_on', [$query->from, $query->to])->where('created_at', '<=', $query->atText())->orderBy('id')->get()->all();
        $references = Charge::query()->whereIn('public_id', array_map(static fn (Payment $payment): string => $payment->reference, $payments))->whereNotNull('provider_reference')->pluck('provider_reference', 'public_id')->all();
        $open = [];
        foreach ($payments as $payment) {
            $open[$payment->public_id] = $payment;
        }
        $left = [];
        foreach ($feed as $entry) {
            $found = null;
            foreach ($open as $id => $payment) {
                if ($entry->providerReference !== null && ($references[$payment->reference] ?? null) === $entry->providerReference && $payment->amount === $entry->amount) {
                    $found = $id;

                    break;
                }
            }
            if ($found === null) {
                $left[] = $entry;

                continue;
            }
            unset($open[$found]);
        }
        $unmatched = [];
        foreach ($left as $entry) {
            $pairs = array_keys(array_filter($open, static fn (Payment $payment): bool => $payment->received_on === $entry->day && $payment->amount === $entry->amount));
            $same = array_filter($left, static fn (AccountingFeedEntry $other): bool => $other->day === $entry->day && $other->amount === $entry->amount);
            if (count($pairs) === 1 && count($same) === 1) {
                unset($open[$pairs[0]]);

                continue;
            }
            $unmatched[] = new ReconciliationDifference(ReconciliationDifferenceType::InBooksNotOnLedger, $entry->day, $name, $entry->providerReference ?? $entry->externalId, reportedAmount: new Money($entry->amount, $entry->currency));
        }
        foreach ($open as $payment) {
            $unmatched[] = new ReconciliationDifference(ReconciliationDifferenceType::NotInBooks, $payment->received_on, $name, $references[$payment->reference] ?? null, $payment->public_id, ledgerAmount: new Money($payment->amount, $payment->currency));
        }

        return $unmatched;
    }
}
