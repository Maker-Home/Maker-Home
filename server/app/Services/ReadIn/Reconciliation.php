<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentTransactionType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\ReadIn\ReadInType;
use App\Enums\ReadIn\ReconciliationDifferenceType;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\ReadIn\ExternalSale;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutItem;
use App\Models\ReadIn\ProviderTransaction;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Services\PaymentReports\KeptPaymentReports;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\ReadIn\ReconciledPayout;
use App\Support\ReadIn\ReconciliationDifference;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sets the payouts read from the payment companies beside the ledger, and names each difference
 * (docs/design.md PAY-14, P6, P7). Everything it answers is worked out when it is asked, from the payouts,
 * the charges taken here, the payments on the ledger and the reports the payment companies sent, and
 * nothing is stored or written.
 *
 * A charge a payout carried is a payment here when the company's id for it is the id of a charge taken
 * here through the same plugin whose payment is on the ledger, the id given for a payment the import
 * brought, or the id of a payment of a subscription the company runs itself that the ledger holds under
 * the same plugin ({@see LegacySubscriptionPayments::reference()}). A payment of such a subscription held
 * for no member is not on the ledger, and so is not a payment here. A charge a payout carried is also a
 * payment here where the company's id for it is that of a sale the same plugin reported as taken at the
 * company's own register and that was read in by the run's moment (PAY-61): it then counts towards what
 * the payout's charges came to with the sale's amount, and is no charge not on the ledger. A sale read in
 * is never named as not paid out, since a sale paid in cash at the register is in no payout. A payout is
 * in a period when it was paid out on one of its days, in the organization's time zone. A run for a past period reads the payouts read and the payments recorded by that period's end;
 * the reports kept, those that contradict, the marks and the plugins in use are as they stand now, since
 * nothing records them at a past moment.
 *
 * A payment company whose plugin lists its own charges and refunds one by one (`reportsTransactions`) is
 * also compared payment by payment while its plugin is on, whatever the payment settings offer at checkout,
 * so one that takes no new payment is compared too. A listed transaction is of the period its own moment is in, and is compared in any run made after
 * it was read in, whenever that was, while the ledger is read as it stood at the run's moment, but for a
 * payment an import brought, which is counted by the day it was received whenever its row was written. Each
 * charge it listed in the period is a payment here by the same ids a payout's charge is, and each refund
 * it listed is a refund order of the plugin that succeeded by the run's moment with the same id: one that
 * is neither is not on the ledger, and one matched to another amount differs. Each payment received in
 * the period at the plugin (taken through it, or brought by the import from a source the setting names it
 * for) whose company id no listed charge has, and each refund order that succeeded in the period whose id
 * no listed refund has, is not listed, on a day the list is read, now, to the end of; one of a later day
 * is not named, and the plugin is named as reading behind. A payment the import brought with
 * no company id is set beside the listed charges that matched nothing by its amount, its currency and its
 * day: where exactly one of each is there they are matched by amount, and where more than one could pair on
 * either side none is paired and each is named with how many of the other side it could be the same as. A
 * refund the import brought is set beside the listed refunds that matched nothing the same way (R498). No
 * card digit is read for this (P4). A listed transaction is read as it was first written.
 */
final readonly class Reconciliation
{
    /** The most ids asked about in one statement. */
    private const int BATCH = 1_000;

    /** The format a moment is compared in: microseconds and the offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The order the types are named in, on one day. */
    private const array TYPE_ORDER = [
        ReconciliationDifferenceType::NotReported->value,
        ReconciliationDifferenceType::ReadingBehind->value,
        ReconciliationDifferenceType::AmountDiffers->value,
        ReconciliationDifferenceType::NotOnLedger->value,
        ReconciliationDifferenceType::InBooksNotOnLedger->value,
        ReconciliationDifferenceType::NotInBooks->value,
        ReconciliationDifferenceType::NotPaidOut->value,
        ReconciliationDifferenceType::NotListed->value,
        ReconciliationDifferenceType::MatchedByAmount->value,
        ReconciliationDifferenceType::ReportUnmatched->value,
        ReconciliationDifferenceType::ReportContradicts->value,
    ];

    /**
     * @param  PluginRegistry  $registry  The payment plugins in use, and what each declares.
     * @param  ReadInMarks  $marks  How far each plugin's payouts are read.
     * @param  KeptPaymentReports  $kept  The reports that matched no charge.
     * @param  MembershipDays  $days  The days of the organization's time zone.
     * @param  ExternalSalesTable  $externalSalesTable  Whether the tables of the sales read in are there yet.
     * @param  SettingsReader  $settings  The payment plugin of each import source's payments.
     * @param  LedgerReader  $reader  What each refund the import brought gave back.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ReadInMarks $marks,
        private KeptPaymentReports $kept,
        private MembershipDays $days,
        private ExternalSalesTable $externalSalesTable,
        private SettingsReader $settings,
        private LedgerReader $reader,
    ) {}

    /**
     * The payouts paid out in a query's period, of one plugin where its parameter `pluginId` names one,
     * each set beside the ledger, the earliest first.
     *
     * @param  ReportQuery  $query  The period, the moment and the parameters.
     * @param  ?int  $limit  The most to give; null for every one.
     * @return list<ReconciledPayout>
     */
    public function payouts(ReportQuery $query, ?int $limit = null): array
    {
        $plugins = $this->plugins($query);
        if ($plugins === []) {
            return [];
        }
        $found = Payout::query()->whereIn('plugin_id', array_keys($plugins))
            ->where('paid_out_at', '>', $this->startOf($query))->where('paid_out_at', '<=', $query->atText())
            ->where('created_at', '<=', $query->atText())
            ->orderBy('paid_out_at')->orderBy('id');
        if ($limit !== null) {
            $found->limit($limit);
        }
        /** @var list<Payout> $payouts */
        $payouts = array_values($found->get()->all());
        $charges = [];
        foreach (array_chunk(array_map(static fn (Payout $payout): int => $payout->id, $payouts), self::BATCH) as $keys) {
            foreach (PayoutItem::query()->whereIn('payout_id', $keys)->where('type', 'payment')->orderBy('position')->get(['payout_id', 'provider_reference']) as $charge) {
                $charges[$charge->payout_id][] = $charge->provider_reference;
            }
        }
        $byPlugin = [];
        foreach ($payouts as $payout) {
            $byPlugin[$payout->plugin_id] = [...($byPlugin[$payout->plugin_id] ?? []), ...($charges[$payout->id] ?? [])];
        }
        $matched = [];
        foreach ($byPlugin as $pluginKey => $references) {
            $matched[$pluginKey] = $this->paymentsOf($plugins[$pluginKey], $references, $query);
            $matched[$pluginKey] += $this->salesOf($plugins[$pluginKey], array_values(array_filter($references, static fn (string $reference): bool => ! isset($matched[$pluginKey][$reference]))), $query);
        }
        $reconciled = [];
        foreach ($payouts as $payout) {
            $unmatched = [];
            $onLedger = new Money(0, $payout->currency);
            foreach ($charges[$payout->id] ?? [] as $reference) {
                $found = $matched[$payout->plugin_id][$reference] ?? null;
                if ($found === null) {
                    $unmatched[] = $reference;
                } elseif ($found->currency === $payout->currency) {
                    $onLedger = $onLedger->plus(new Money($found->amount, $found->currency));
                }
            }
            $reconciled[] = new ReconciledPayout($payout, $this->days->dayOf($payout->paid_out_at), $plugins[$payout->plugin_id]->name, $unmatched, count($charges[$payout->id] ?? []), $onLedger->amount);
        }

        return $reconciled;
    }

    /**
     * Every difference of a query's period, of one plugin where its parameter `pluginId` names one: a
     * plugin's first, then by day, then by type.
     *
     * @param  ReportQuery  $query  The period, the moment and the parameters.
     * @return list<ReconciliationDifference>
     */
    public function differences(ReportQuery $query): array
    {
        $plugins = $this->plugins($query);
        if ($plugins === []) {
            return [];
        }
        $installed = [];
        foreach ($this->registry->installed() as $plugin) {
            $installed[$plugin->id->value] = $plugin;
        }
        $listing = array_filter($plugins, static fn (PluginRecord $plugin): bool => self::declares($installed[$plugin->public_id] ?? null, PaymentAbility::ReportsTransactions));
        // A plugin that lists its transactions and reports no payouts has no payout to be in: its payments are set beside its list alone.
        $paidOut = array_filter($plugins, static fn (PluginRecord $plugin): bool => ! isset($listing[$plugin->id]) || self::declares($installed[$plugin->public_id] ?? null, PaymentAbility::ReportsSettlements));
        $differences = [...$this->ofPlugins($plugins, $query), ...$this->ofPayouts($query), ...$this->notPaidOut($paidOut, $query), ...$this->ofTransactions($listing, $installed, $query),
            ...$this->unmatchedReports($plugins, $query), ...$this->contradictingReports($plugins, $query)];
        $order = array_flip(self::TYPE_ORDER);
        usort($differences, static fn (ReconciliationDifference $one, ReconciliationDifference $other): int => [$one->day !== null, $one->day, $order[$one->type->value], $one->providerReference]
            <=> [$other->day !== null, $other->day, $order[$other->type->value], $other->providerReference]);

        return $differences;
    }

    /**
     * Each plugin that is on and reports neither payouts nor its transactions, each that reports payouts
     * whose payouts are not read up to the period's end, and each that lists its transactions whose
     * transactions are not read up to the period's end.
     *
     * @param  array<int, PluginRecord>  $plugins  The plugins asked about, by row key.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function ofPlugins(array $plugins, ReportQuery $query): array
    {
        $differences = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            if ($plugin->recordId === null || ! isset($plugins[$plugin->recordId])) {
                continue;
            }
            if (! $plugin->can(PaymentAbility::ReportsSettlements)) {
                if (! $plugin->can(PaymentAbility::ReportsTransactions)) {
                    $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::NotReported, null, $plugin->name());
                }

                continue;
            }
            $differences = [...$differences, ...$this->behind($plugin, $plugin->recordId, ReadInType::Payouts, $query)];
        }
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            if ($plugin->recordId !== null && isset($plugins[$plugin->recordId]) && $plugin->can(PaymentAbility::ReportsTransactions)) {
                $differences = [...$differences, ...$this->behind($plugin, $plugin->recordId, ReadInType::Transactions, $query)];
            }
        }

        return $differences;
    }

    /**
     * The plugin as reading behind where one type of its reads has not come, now, up to the period's end;
     * nothing otherwise. The row's reference is the type of read, so a plugin behind in both reads gives
     * two rows that differ.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $pluginKey  The row key of its record.
     * @param  ReadInType  $type  The type of read.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function behind(InstalledPlugin $plugin, int $pluginKey, ReadInType $type, ReportQuery $query): array
    {
        $readUntil = $this->marks->readUntil($pluginKey, $type);

        return $readUntil !== null && $readUntil >= $query->at ? []
            : [new ReconciliationDifference(ReconciliationDifferenceType::ReadingBehind, $readUntil === null ? null : $this->days->dayOf($readUntil), $plugin->name(), $type->value)];
    }

    /**
     * The first day of a query's period that a plugin's list of its transactions is not read to the end
     * of, now; null where the list is read, now, up to the period's end. A payment or a refund of that day
     * or later is not named as not listed, since the list may yet hold it.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ReportQuery  $query  The query.
     */
    private function unreadFrom(PluginRecord $plugin, ReportQuery $query): ?string
    {
        $readUntil = $this->marks->readUntil($plugin->id, ReadInType::Transactions);
        if ($readUntil !== null && $readUntil >= $query->at) {
            return null;
        }

        return $readUntil === null ? $query->from : $this->days->dayOf($readUntil);
    }

    /**
     * Each payout whose gross is not the ledger's for its charges, and each charge a payout carried that
     * is no payment here.
     *
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function ofPayouts(ReportQuery $query): array
    {
        $differences = [];
        foreach ($this->payouts($query) as $reconciled) {
            $day = $reconciled->day;
            if ($reconciled->difference() !== 0) {
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::AmountDiffers, $day, $reconciled->pluginName, $reconciled->payout->provider_reference,
                    ledgerAmount: $reconciled->money($reconciled->onLedger), reportedAmount: $reconciled->money($reconciled->payout->gross));
            }
            foreach ($reconciled->unmatched as $reference) {
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::NotOnLedger, $day, $reconciled->pluginName, $reference);
            }
        }

        return $differences;
    }

    /**
     * Each payment taken through a plugin and received in the period whose charge is in no payout of that
     * plugin read by the period's end.
     *
     * @param  array<int, PluginRecord>  $plugins  The plugins asked about, by row key, but those that list their transactions and report no payouts.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function notPaidOut(array $plugins, ReportQuery $query): array
    {
        $byPublicId = [];
        foreach ($plugins as $plugin) {
            $byPublicId[$plugin->public_id] = $plugin;
        }
        $prefixes = $this->subscriptionPrefixes($plugins);
        $differences = [];
        $payments = Payment::query()->whereIn('plugin', array_keys($byPublicId))->where('method', LedgerPaymentMethod::Plugin->value)
            ->whereBetween('received_on', [$query->from, $query->to])->where('created_at', '<=', $query->atText())->orderBy('id');
        foreach ($payments->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Payment> $inChunk */
            $inChunk = array_values($chunk->all());
            $charges = Charge::query()->whereIn('public_id', array_map(static fn (Payment $payment): string => $payment->reference, $inChunk))
                ->whereNotNull('provider_reference')->pluck('provider_reference', 'public_id')->all();
            foreach ($inChunk as $payment) {
                $start = $prefixes[(string) $payment->plugin] ?? null;
                if ($start !== null && str_starts_with($payment->reference, $start) && strlen($payment->reference) > strlen($start)) {
                    $charges[$payment->reference] ??= substr($payment->reference, strlen($start));
                }
            }
            $paidOut = [];
            foreach ($byPublicId as $plugin) {
                $references = array_values(array_filter(array_map(static fn (Payment $payment): ?string => $payment->plugin === $plugin->public_id ? ($charges[$payment->reference] ?? null) : null, $inChunk)));
                foreach (PayoutItem::query()->join('payouts', 'payouts.id', '=', 'payout_items.payout_id')->where('payouts.plugin_id', $plugin->id)
                    ->where('payout_items.type', 'payment')->where('payouts.created_at', '<=', $query->atText())->whereIn('payout_items.provider_reference', $references)
                    ->pluck('payout_items.provider_reference')->all() as $reference) {
                    $paidOut[$plugin->id][(string) $reference] = true;
                }
            }
            $payers = $this->people(array_map(static fn (Payment $payment): int => $payment->payer_person_id, $inChunk));
            foreach ($inChunk as $payment) {
                $plugin = $byPublicId[(string) $payment->plugin];
                $reference = $charges[$payment->reference] ?? null;
                if ($reference !== null && isset($paidOut[$plugin->id][$reference])) {
                    continue;
                }
                $payer = $payers[$payment->payer_person_id] ?? null;
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::NotPaidOut, $payment->received_on, $plugin->name, $reference === null ? null : (string) $reference,
                    $payment->public_id, $payer?->publicId(), $payer?->display_name, new Money($payment->amount, $payment->currency));
            }
        }

        return $differences;
    }

    /**
     * The differences of each plugin that lists its transactions: its listed charges and refunds set beside
     * the ledger, the payments and refund orders at it that it did not list, and the payments and the
     * refunds the import brought with no company id set beside the listed charges and refunds that matched
     * nothing.
     *
     * @param  array<int, PluginRecord>  $listing  The plugins asked about that list their transactions, by row key.
     * @param  array<string, InstalledPlugin>  $installed  Every installed plugin, by its public id.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function ofTransactions(array $listing, array $installed, ReportQuery $query): array
    {
        if ($listing === []) {
            return [];
        }
        $prefixes = $this->importedPrefixes($listing, $installed);
        $differences = [];
        foreach ($listing as $key => $plugin) {
            $unreadFrom = $this->unreadFrom($plugin, $query);
            [$ofCharges, $unmatched] = $this->listedCharges($plugin, $query);
            [$ofPayments, $withoutId] = $this->unlistedPayments($plugin, $prefixes[$key] ?? [], $unreadFrom, $query);
            [$ofRefunds, $unmatchedRefunds] = $this->listedRefunds($plugin, $query);
            $differences = [...$differences, ...$ofCharges, ...$ofRefunds, ...$ofPayments, ...$this->unlistedRefunds($plugin, $unreadFrom, $query),
                ...$this->byAmount($plugin, $unmatched, $withoutId, $unreadFrom),
                ...$this->refundsByAmount($plugin, $unmatchedRefunds, $this->importedRefunds($prefixes[$key] ?? [], $query), $unreadFrom)];
        }

        return $differences;
    }

    /**
     * The start of the ledger's reference of a payment the import brought ({@see MoneyImport::paymentKey()}),
     * for each import source the setting names a plugin that lists its transactions for, by that plugin's
     * row key. The setting is read once.
     *
     * @param  array<int, PluginRecord>  $listing  The plugins that list their transactions, by row key.
     * @param  array<string, InstalledPlugin>  $installed  Every installed plugin, by its public id.
     * @return array<int, list<string>>
     */
    private function importedPrefixes(array $listing, array $installed): array
    {
        $named = $this->settings->structured(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN);
        $keys = [];
        foreach ($listing as $key => $plugin) {
            $keys[$plugin->public_id] = $key;
        }
        $prefixes = [];
        foreach ($installed as $source) {
            $paymentPlugin = $named[$source->name()] ?? null;
            if (is_string($paymentPlugin) && isset($keys[$paymentPlugin])) {
                $prefixes[$keys[$paymentPlugin]][] = MoneyImport::paymentKey($source->id->value, '');
            }
        }

        return $prefixes;
    }

    /**
     * Each charge a plugin listed in the period, whenever it was read in, set beside the ledger:
     * one matched to a payment or a sale read in of another amount is named, and each that matched
     * nothing is given back by its amount and day, to be set beside the payments the import brought with no
     * company id.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ReportQuery  $query  The query.
     * @return array{0: list<ReconciliationDifference>, 1: array<string, list<ProviderTransaction>>}
     */
    private function listedCharges(PluginRecord $plugin, ReportQuery $query): array
    {
        $differences = [];
        $unmatched = [];
        foreach ($this->listed($plugin, PaymentTransactionType::Charge, $query)->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<ProviderTransaction> $inChunk */
            $inChunk = array_values($chunk->all());
            $references = array_map(static fn (ProviderTransaction $transaction): string => $transaction->provider_reference, $inChunk);
            $payments = $this->paymentsOf($plugin, $references, $query);
            $sales = $this->salesOf($plugin, array_values(array_filter($references, static fn (string $reference): bool => ! isset($payments[$reference]))), $query);
            $differing = array_filter($inChunk, static fn (ProviderTransaction $transaction): bool => isset($payments[$transaction->provider_reference])
                && ! self::same($payments[$transaction->provider_reference]->amount, $payments[$transaction->provider_reference]->currency, $transaction));
            $payers = $this->people(array_values(array_map(static fn (ProviderTransaction $transaction): int => $payments[$transaction->provider_reference]->payer_person_id, $differing)));
            foreach ($inChunk as $transaction) {
                $reference = $transaction->provider_reference;
                $day = $this->days->dayOf($transaction->happened_at);
                $reported = new Money($transaction->amount, $transaction->currency);
                $payment = $payments[$reference] ?? null;
                $sale = $sales[$reference] ?? null;
                if ($payment !== null) {
                    if (! self::same($payment->amount, $payment->currency, $transaction)) {
                        $differences[] = $this->ofPayment(ReconciliationDifferenceType::AmountDiffers, $day, $plugin, $reference, $payment, $payers[$payment->payer_person_id] ?? null, $reported);
                    }
                } elseif ($sale !== null) {
                    if (! self::same($sale->amount, $sale->currency, $transaction)) {
                        $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::AmountDiffers, $day, $plugin->name, $reference, ledgerAmount: new Money($sale->amount, $sale->currency), reportedAmount: $reported);
                    }
                } else {
                    $unmatched[self::candidate($day, $reported)][] = $transaction;
                }
            }
        }

        return [$differences, $unmatched];
    }

    /**
     * Each refund a plugin listed in the period, whenever it was read in, matched to an order of another
     * amount; and each that is no refund order of the plugin that succeeded by then with its id, given back
     * by its amount and day, to be set beside the refunds the import brought.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ReportQuery  $query  The query.
     * @return array{0: list<ReconciliationDifference>, 1: array<string, list<ProviderTransaction>>}
     */
    private function listedRefunds(PluginRecord $plugin, ReportQuery $query): array
    {
        $differences = [];
        $unmatched = [];
        foreach ($this->listed($plugin, PaymentTransactionType::Refund, $query)->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<ProviderTransaction> $inChunk */
            $inChunk = array_values($chunk->all());
            $orders = [];
            foreach ($this->succeeded($plugin, $query)->whereIn('provider_reference', array_map(static fn (ProviderTransaction $transaction): string => $transaction->provider_reference, $inChunk))->get() as $order) {
                $orders[(string) $order->provider_reference] ??= $order;
            }
            $differing = [];
            foreach ($inChunk as $transaction) {
                $order = $orders[$transaction->provider_reference] ?? null;
                if ($order !== null && ! self::same($order->amount, $order->currency, $transaction)) {
                    $differing[] = $order;
                }
            }
            [$payments, $payers] = $this->ofOrders($differing);
            foreach ($inChunk as $transaction) {
                $day = $this->days->dayOf($transaction->happened_at);
                $reported = new Money($transaction->amount, $transaction->currency);
                $order = $orders[$transaction->provider_reference] ?? null;
                if ($order === null) {
                    $unmatched[self::candidate($day, $reported)][] = $transaction;
                } elseif (! self::same($order->amount, $order->currency, $transaction)) {
                    $differences[] = $this->ofOrder(ReconciliationDifferenceType::AmountDiffers, $day, $plugin, $order, $payments, $payers, $reported);
                }
            }
        }

        return [$differences, $unmatched];
    }

    /**
     * The refunds the import brought of the payments it brought from each source the setting names the
     * plugin for, given back in the period, whenever they were written (R498): each with its payment and
     * its payer, by its amount and day. The source gives no company id for them.
     *
     * @param  list<string>  $prefixes  The start of the reference of a payment brought from each source the setting names it for.
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<array{0: Refund, 1: Payment, 2: ?Person, 3: Money}>>
     */
    private function importedRefunds(array $prefixes, ReportQuery $query): array
    {
        if ($prefixes === []) {
            return [];
        }
        $refunds = Refund::query()->where('brought_by_import', true)->whereBetween('given_back_on', [$query->from, $query->to])
            ->whereIn('payment_id', Payment::query()->select('id')->where('brought_by_import', true)->where(static function (Builder $at) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $at->orWhere('reference', 'like', addcslashes($prefix, '\\%_').'%');
                }
            }))->orderBy('id')->get()->all();
        if ($refunds === []) {
            return [];
        }
        $totals = $this->reader->refundTotals(array_values(array_map(static fn (Refund $refund): int => $refund->id, $refunds)));
        /** @var array<int, Payment> $payments */
        $payments = Payment::query()->whereIn('id', array_values(array_unique(array_map(static fn (Refund $refund): int => $refund->payment_id, $refunds))))->get()->keyBy('id')->all();
        $payers = $this->people(array_values(array_map(static fn (Payment $payment): int => $payment->payer_person_id, $payments)));
        $byKey = [];
        foreach ($refunds as $refund) {
            $payment = $payments[$refund->payment_id];
            $money = new Money($totals[$refund->id] ?? 0, $payment->currency);
            $byKey[self::candidate((string) $refund->given_back_on, $money)][] = [$refund, $payment, $payers[$payment->payer_person_id] ?? null, $money];
        }

        return $byKey;
    }

    /**
     * The listed refunds that matched nothing set beside the refunds the import brought, by amount, currency
     * and day, as {@see byAmount()} sets charges beside payments: exactly one of each is matched by amount;
     * otherwise each is named with how many of the other side it could be. A refund given back on a day
     * the list is not read to the end of is not named as not listed.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  array<string, list<ProviderTransaction>>  $unmatched  The listed refunds that matched nothing, by amount and day.
     * @param  array<string, list<array{0: Refund, 1: Payment, 2: ?Person, 3: Money}>>  $brought  The refunds the import brought, by amount and day.
     * @param  ?string  $unreadFrom  The first day the list is not read to the end of; null where it is read to the period's end.
     * @return list<ReconciliationDifference>
     */
    private function refundsByAmount(PluginRecord $plugin, array $unmatched, array $brought, ?string $unreadFrom): array
    {
        $differences = [];
        $ofRefund = static fn (ReconciliationDifferenceType $type, array $one, ?string $reference, ?Money $reported, ?int $possible): ReconciliationDifference => new ReconciliationDifference(
            $type, (string) $one[0]->given_back_on, $plugin->name, $reference, $one[1]->public_id, $one[2]?->publicId(), $one[2]?->display_name, $one[3], $reported, $possible,
        );
        foreach (array_unique([...array_keys($unmatched), ...array_keys($brought)]) as $key) {
            $listed = $unmatched[$key] ?? [];
            $here = $brought[$key] ?? [];
            if (count($listed) === 1 && count($here) === 1) {
                $differences[] = $ofRefund(ReconciliationDifferenceType::MatchedByAmount, $here[0], $listed[0]->provider_reference, new Money($listed[0]->amount, $listed[0]->currency), null);

                continue;
            }
            foreach ($listed as $transaction) {
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::NotOnLedger, $this->days->dayOf($transaction->happened_at), $plugin->name, $transaction->provider_reference,
                    reportedAmount: new Money($transaction->amount, $transaction->currency), possibleMatches: $here === [] ? null : count($here));
            }
            foreach ($here as $one) {
                if (self::unread((string) $one[0]->given_back_on, $unreadFrom)) {
                    continue;
                }
                $differences[] = $ofRefund(ReconciliationDifferenceType::NotListed, $one, null, null, $listed === [] ? null : count($listed));
            }
        }

        return $differences;
    }

    /**
     * Each payment received in the period and recorded by the query's moment at a plugin that lists its
     * transactions, whose company id no charge the plugin listed has: one taken through the plugin, and
     * one the import brought from a source the setting names the plugin for. One received on a day the
     * list is not read to the end of is not named. One the import brought with no company id is given
     * back by its amount and day instead, with its payer, to be set beside the listed charges that matched
     * nothing.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  list<string>  $prefixes  The start of the reference of a payment brought from each source the setting names it for.
     * @param  ?string  $unreadFrom  The first day the list is not read to the end of; null where it is read to the period's end.
     * @param  ReportQuery  $query  The query.
     * @return array{0: list<ReconciliationDifference>, 1: array<string, list<array{0: Payment, 1: ?Person}>>}
     */
    private function unlistedPayments(PluginRecord $plugin, array $prefixes, ?string $unreadFrom, ReportQuery $query): array
    {
        $start = $this->subscriptionPrefixes([$plugin->id => $plugin])[$plugin->public_id] ?? null;
        $payments = Payment::query()->where('method', LedgerPaymentMethod::Plugin->value)->whereBetween('received_on', [$query->from, $query->to])->where(self::recordedBy($query))
            ->where(static function (Builder $at) use ($plugin, $prefixes): void {
                $at->where('plugin', $plugin->public_id);
                foreach ($prefixes as $prefix) {
                    $at->orWhere('reference', 'like', addcslashes($prefix, '\\%_').'%');
                }
            })->orderBy('id');
        $differences = [];
        $withoutId = [];
        foreach ($payments->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Payment> $inChunk */
            $inChunk = array_values($chunk->all());
            $imported = array_values(array_filter($inChunk, static fn (Payment $payment): bool => self::startsWithAny($payment->reference, $prefixes)));
            $charges = Charge::query()->where('plugin_id', $plugin->id)->whereIn('public_id', array_map(static fn (Payment $payment): string => $payment->reference, $inChunk))
                ->whereNotNull('provider_reference')->pluck('provider_reference', 'public_id')->all();
            $details = ImportedPaymentDetail::query()->whereIn('payment_id', array_map(static fn (Payment $payment): int => $payment->id, $imported))
                ->whereNotNull('provider_reference')->pluck('provider_reference', 'payment_id')->all();
            $ids = [];
            foreach ($inChunk as $payment) {
                $id = self::startsWithAny($payment->reference, $prefixes) ? ($details[$payment->id] ?? null) : ($charges[$payment->reference] ?? null);
                if ($id === null && $start !== null && str_starts_with($payment->reference, $start) && strlen($payment->reference) > strlen($start)) {
                    $id = substr($payment->reference, strlen($start));
                }
                $ids[$payment->id] = $id === null ? null : (string) $id;
            }
            $listed = array_flip(array_map(strval(...), ProviderTransaction::query()->where('plugin_id', $plugin->id)->where('type', PaymentTransactionType::Charge->value)
                ->whereIn('provider_reference', array_values(array_filter($ids, static fn (?string $id): bool => $id !== null)))->pluck('provider_reference')->all()));
            $unlisted = array_values(array_filter($inChunk, static fn (Payment $payment): bool => $ids[$payment->id] === null || ! isset($listed[$ids[$payment->id]])));
            $payers = $this->people(array_map(static fn (Payment $payment): int => $payment->payer_person_id, $unlisted));
            foreach ($unlisted as $payment) {
                $payer = $payers[$payment->payer_person_id] ?? null;
                if ($ids[$payment->id] === null && self::startsWithAny($payment->reference, $prefixes)) {
                    $withoutId[self::candidate($payment->received_on, new Money($payment->amount, $payment->currency))][] = [$payment, $payer];

                    continue;
                }
                if (self::unread($payment->received_on, $unreadFrom)) {
                    continue;
                }
                $differences[] = $this->ofPayment(ReconciliationDifferenceType::NotListed, $payment->received_on, $plugin, $ids[$payment->id], $payment, $payer, null);
            }
        }

        return [$differences, $withoutId];
    }

    /**
     * Each refund order of a plugin that lists its transactions that succeeded with its money given back
     * in the period, by the query's moment, on a day the list is read to the end of, whose company id no
     * refund the plugin listed has.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ?string  $unreadFrom  The first day the list is not read to the end of; null where it is read to the period's end.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function unlistedRefunds(PluginRecord $plugin, ?string $unreadFrom, ReportQuery $query): array
    {
        $differences = [];
        $orders = $this->succeeded($plugin, $query)->whereBetween('given_back_on', [$query->from, $query->to]);
        if ($unreadFrom !== null) {
            $orders->where('given_back_on', '<', $unreadFrom);
        }
        foreach ($orders->orderBy('id')->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<RefundOrder> $inChunk */
            $inChunk = array_values($chunk->all());
            $references = array_values(array_filter(array_map(static fn (RefundOrder $order): ?string => $order->provider_reference, $inChunk), static fn (?string $reference): bool => $reference !== null));
            $listed = array_flip(array_map(strval(...), ProviderTransaction::query()->where('plugin_id', $plugin->id)->where('type', PaymentTransactionType::Refund->value)
                ->whereIn('provider_reference', $references)->pluck('provider_reference')->all()));
            $unlisted = array_values(array_filter($inChunk, static fn (RefundOrder $order): bool => $order->provider_reference === null || ! isset($listed[$order->provider_reference])));
            [$payments, $payers] = $this->ofOrders($unlisted);
            foreach ($unlisted as $order) {
                $differences[] = $this->ofOrder(ReconciliationDifferenceType::NotListed, (string) $order->given_back_on, $plugin, $order, $payments, $payers, null);
            }
        }

        return $differences;
    }

    /**
     * The listed charges that matched nothing set beside the payments the import brought with no company
     * id, by amount, currency and day: where exactly one of each is there, the two are matched by amount;
     * otherwise none of them is paired, and each is named with how many of the other side it could be. A
     * payment received on a day the list is not read to the end of is still set beside the charges, and is
     * not named as not listed.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  array<string, list<ProviderTransaction>>  $unmatched  The listed charges that matched nothing, by amount and day.
     * @param  array<string, list<array{0: Payment, 1: ?Person}>>  $withoutId  The payments with no company id, each with its payer, by amount and day.
     * @param  ?string  $unreadFrom  The first day the list is not read to the end of; null where it is read to the period's end.
     * @return list<ReconciliationDifference>
     */
    private function byAmount(PluginRecord $plugin, array $unmatched, array $withoutId, ?string $unreadFrom): array
    {
        $differences = [];
        foreach (array_unique([...array_keys($unmatched), ...array_keys($withoutId)]) as $key) {
            $charges = $unmatched[$key] ?? [];
            $payments = $withoutId[$key] ?? [];
            if (count($charges) === 1 && count($payments) === 1) {
                [$payment, $payer] = $payments[0];
                $differences[] = $this->ofPayment(ReconciliationDifferenceType::MatchedByAmount, $payment->received_on, $plugin, $charges[0]->provider_reference, $payment, $payer, new Money($charges[0]->amount, $charges[0]->currency));

                continue;
            }
            foreach ($charges as $charge) {
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::NotOnLedger, $this->days->dayOf($charge->happened_at), $plugin->name, $charge->provider_reference,
                    reportedAmount: new Money($charge->amount, $charge->currency), possibleMatches: $payments === [] ? null : count($payments));
            }
            foreach ($payments as [$payment, $payer]) {
                if (self::unread($payment->received_on, $unreadFrom)) {
                    continue;
                }
                $differences[] = $this->ofPayment(ReconciliationDifferenceType::NotListed, $payment->received_on, $plugin, null, $payment, $payer, null, $charges === [] ? null : count($charges));
            }
        }

        return $differences;
    }

    /**
     * The transactions of one type a plugin listed with their moment in the query's period, whenever they
     * were read in, the first read first.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  PaymentTransactionType  $type  Charges or refunds.
     * @param  ReportQuery  $query  The query.
     * @return Builder<ProviderTransaction>
     */
    private function listed(PluginRecord $plugin, PaymentTransactionType $type, ReportQuery $query): Builder
    {
        return ProviderTransaction::query()->where('plugin_id', $plugin->id)->where('type', $type->value)
            ->where('happened_at', '>', $this->startOf($query))->where('happened_at', '<=', $query->atText())->orderBy('id');
    }

    /**
     * The refund orders of a plugin that succeeded by the query's moment.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ReportQuery  $query  The query.
     * @return Builder<RefundOrder>
     */
    private function succeeded(PluginRecord $plugin, ReportQuery $query): Builder
    {
        return RefundOrder::query()->where('plugin_id', $plugin->id)->where('state', PaymentReportsRefundState::Succeeded->value)->where('settled_at', '<=', $query->atText());
    }

    /**
     * The payments some refund orders give back of, by row key, and their payers, by row key.
     *
     * @param  list<RefundOrder>  $orders  The orders.
     * @return array{0: array<int, Payment>, 1: array<int, Person>}
     */
    private function ofOrders(array $orders): array
    {
        if ($orders === []) {
            return [[], []];
        }
        /** @var array<int, Payment> $payments */
        $payments = Payment::query()->whereIn('id', array_values(array_unique(array_map(static fn (RefundOrder $order): int => $order->payment_id, $orders))))->get()->keyBy('id')->all();

        return [$payments, $this->people(array_map(static fn (RefundOrder $order): int => $order->person_id, $orders))];
    }

    /**
     * A difference of a payment here, with its payer and the ledger's amount of it.
     *
     * @param  ReconciliationDifferenceType  $type  What differs.
     * @param  string  $day  The day it is of.
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ?string  $reference  The company's id for it; null for none.
     * @param  Payment  $payment  The payment.
     * @param  ?Person  $payer  Who paid it.
     * @param  ?Money  $reported  What the company listed; null where it listed nothing.
     * @param  ?int  $possibleMatches  How many listed charges it could be the same as; null where it is not set beside any.
     */
    private function ofPayment(ReconciliationDifferenceType $type, string $day, PluginRecord $plugin, ?string $reference, Payment $payment, ?Person $payer, ?Money $reported, ?int $possibleMatches = null): ReconciliationDifference
    {
        return new ReconciliationDifference($type, $day, $plugin->name, $reference, $payment->public_id, $payer?->publicId(), $payer?->display_name, new Money($payment->amount, $payment->currency), $reported, $possibleMatches);
    }

    /**
     * A difference of a refund order, with its payment, its payer and its amount as the ledger's.
     *
     * @param  ReconciliationDifferenceType  $type  What differs.
     * @param  string  $day  The day it is of.
     * @param  PluginRecord  $plugin  The plugin.
     * @param  RefundOrder  $order  The order.
     * @param  array<int, Payment>  $payments  The payments of the orders, by row key.
     * @param  array<int, Person>  $payers  The payers of the orders, by row key.
     * @param  ?Money  $reported  What the company listed; null where it listed nothing.
     */
    private function ofOrder(ReconciliationDifferenceType $type, string $day, PluginRecord $plugin, RefundOrder $order, array $payments, array $payers, ?Money $reported): ReconciliationDifference
    {
        $payer = $payers[$order->person_id] ?? null;

        return new ReconciliationDifference($type, $day, $plugin->name, $order->provider_reference, ($payments[$order->payment_id] ?? null)?->public_id,
            $payer?->publicId(), $payer?->display_name, new Money($order->amount, $order->currency), $reported);
    }

    /**
     * Whether an amount and a currency are what a listed transaction moved.
     *
     * @param  int  $amount  The amount, in minor units.
     * @param  string  $currency  Its currency.
     * @param  ProviderTransaction  $transaction  The listed transaction.
     */
    private static function same(int $amount, string $currency, ProviderTransaction $transaction): bool
    {
        return $amount === $transaction->amount && $currency === $transaction->currency;
    }

    /**
     * Whether an installed plugin is a payment plugin that declares an ability.
     *
     * @param  ?InstalledPlugin  $plugin  The plugin; null for one not installed.
     * @param  PaymentAbility  $ability  The ability.
     */
    private static function declares(?InstalledPlugin $plugin, PaymentAbility $ability): bool
    {
        return $plugin !== null && $plugin->manifest->capability === Capability::PaymentInterface && $plugin->can($ability);
    }

    /**
     * The key a listed charge and a payment with no company id are set beside each other by: the day,
     * the currency and the amount.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     * @param  Money  $money  The amount.
     */
    private static function candidate(string $day, Money $money): string
    {
        return $day.' '.$money->currency.' '.$money->amount;
    }

    /**
     * The condition on a payment that it is on the ledger at a query's moment: recorded by then, or brought
     * by an import, which is a past fact counted by the day it was received whenever its row was written,
     * as a listed transaction is.
     *
     * @param  ReportQuery  $query  The query.
     * @return \Closure(Builder<Payment>): void
     */
    private static function recordedBy(ReportQuery $query): \Closure
    {
        return static function (Builder $payment) use ($query): void {
            $payment->where('created_at', '<=', $query->atText())->orWhere('brought_by_import', true);
        };
    }

    /**
     * Whether a day is one the list of a plugin's transactions is not read to the end of.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?string  $unreadFrom  The first day the list is not read to the end of; null where it is read to the period's end.
     */
    private static function unread(string $day, ?string $unreadFrom): bool
    {
        return $unreadFrom !== null && $day >= $unreadFrom;
    }

    /**
     * Whether a reference starts with one of some starts.
     *
     * @param  string  $reference  The reference.
     * @param  list<string>  $prefixes  The starts.
     */
    private static function startsWithAny(string $reference, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each report kept since it matched no charge here, that happened in the period.
     *
     * @param  array<int, PluginRecord>  $plugins  The plugins asked about, by row key.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function unmatchedReports(array $plugins, ReportQuery $query): array
    {
        $start = new \DateTimeImmutable($this->startOf($query));
        $differences = [];
        $after = 0;
        do {
            $batch = $this->kept->after($after);
            foreach ($batch as ['id' => $id, 'pluginKey' => $pluginKey, 'report' => $report]) {
                $after = $id;
                $plugin = $plugins[$pluginKey] ?? null;
                if ($plugin === null || $report->at <= $start || $report->at > $query->at) {
                    continue;
                }
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::ReportUnmatched, $this->days->dayOf($report->at), $plugin->name, $report->providerReference, reportedAmount: $report->amount);
            }
        } while (count($batch) === KeptPaymentReports::BATCH);

        return $differences;
    }

    /**
     * Each charge and each refund settled here that a later report of the company contradicts, where that
     * report came in the period.
     *
     * @param  array<int, PluginRecord>  $plugins  The plugins asked about, by row key.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function contradictingReports(array $plugins, ReportQuery $query): array
    {
        $start = $this->startOf($query);
        $charges = array_values(Charge::query()->whereIn('plugin_id', array_keys($plugins))->whereNotNull('reported_outcome')
            ->where('reported_at', '>', $start)->where('reported_at', '<=', $query->atText())->orderBy('id')->get()->all());
        $orders = array_values(RefundOrder::query()->whereIn('plugin_id', array_keys($plugins))->whereNotNull('reported_outcome')
            ->where('reported_at', '>', $start)->where('reported_at', '<=', $query->atText())->orderBy('id')->get()->all());
        $byReference = [];
        foreach (Payment::query()->whereIn('reference', array_map(static fn (Charge $charge): string => $charge->public_id, $charges))->where('created_at', '<=', $query->atText())->get() as $payment) {
            $byReference[$payment->reference] = $payment;
        }
        $byKey = Payment::query()->whereIn('id', array_map(static fn (RefundOrder $order): int => $order->payment_id, $orders))->get()->keyBy('id')->all();
        $payers = $this->people([...array_filter(array_map(static fn (Charge $charge): ?int => $charge->person_id, $charges)), ...array_map(static fn (RefundOrder $order): int => $order->person_id, $orders)]);
        $differences = [];
        foreach ($charges as $charge) {
            $payment = $byReference[$charge->public_id] ?? null;
            $payer = $charge->person_id === null ? null : ($payers[$charge->person_id] ?? null);
            $differences[] = $this->contradiction($charge->reported_at, $plugins[$charge->plugin_id], $charge->provider_reference, $payment, $payer, $payment === null ? null : new Money($payment->amount, $payment->currency));
        }
        foreach ($orders as $order) {
            $payment = $byKey[$order->payment_id] ?? null;
            $differences[] = $this->contradiction($order->reported_at, $plugins[$order->plugin_id], $order->provider_reference, $payment instanceof Payment ? $payment : null, $payers[$order->person_id] ?? null, new Money($order->amount, $order->currency));
        }

        return $differences;
    }

    /**
     * One report that contradicts how a charge or a refund was settled here.
     *
     * @param  ?\DateTimeInterface  $reportedAt  When the report came, which a contradicted one always has.
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ?string  $providerReference  The company's id for the charge or the refund.
     * @param  ?Payment  $payment  The payment here; null for none.
     * @param  ?Person  $payer  Who paid it; null for none.
     * @param  ?Money  $ledgerAmount  What the ledger has of it.
     */
    private function contradiction(?\DateTimeInterface $reportedAt, PluginRecord $plugin, ?string $providerReference, ?Payment $payment, ?Person $payer, ?Money $ledgerAmount): ReconciliationDifference
    {
        return new ReconciliationDifference(ReconciliationDifferenceType::ReportContradicts, $reportedAt === null ? null : $this->days->dayOf($reportedAt), $plugin->name, $providerReference,
            $payment?->public_id, $payer?->publicId(), $payer?->display_name, $ledgerAmount);
    }

    /**
     * The payments here of some charges a plugin's payouts carried, by the company's id for the charge:
     * those of the charges taken here through the plugin, those the import brought with the id given for
     * them, and those of the subscriptions the company runs itself that the ledger holds under the plugin,
     * recorded by the query's moment.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  list<string>  $references  The company's ids for the charges.
     * @param  ReportQuery  $query  The query.
     * @return array<string, Payment>
     */
    private function paymentsOf(PluginRecord $plugin, array $references, ReportQuery $query): array
    {
        $start = $this->subscriptionPrefixes([$plugin->id => $plugin])[$plugin->public_id] ?? null;
        $payments = [];
        foreach (array_chunk(array_values(array_unique($references)), self::BATCH) as $batch) {
            $charges = Charge::query()->where('plugin_id', $plugin->id)->whereIn('provider_reference', $batch)->pluck('provider_reference', 'public_id')->all();
            foreach (Payment::query()->whereIn('reference', array_keys($charges))->where(self::recordedBy($query))->get() as $payment) {
                $payments[(string) $charges[$payment->reference]] = $payment;
            }
            $imported = ImportedPaymentDetail::query()->whereIn('provider_reference', $batch)->pluck('provider_reference', 'payment_id')->all();
            foreach (Payment::query()->whereIn('id', array_keys($imported))->where(self::recordedBy($query))->get() as $payment) {
                $payments[(string) $imported[$payment->id]] ??= $payment;
            }
            if ($start === null) {
                continue;
            }
            $subscribed = [];
            foreach ($batch as $reference) {
                $subscribed[$start.$reference] = $reference;
            }
            foreach (Payment::query()->where('plugin', $plugin->public_id)->where('method', LedgerPaymentMethod::Plugin->value)->whereIn('reference', array_keys($subscribed))
                ->where(self::recordedBy($query))->get() as $payment) {
                $payments[$subscribed[$payment->reference]] ??= $payment;
            }
        }

        return $payments;
    }

    /**
     * The sales read in of some charges a plugin's payouts carried, by the company's id for the charge:
     * those the plugin reported as taken at the company's own register, read in by the query's moment,
     * and not held by the ledger now ({@see ExternalSales::ledgerHolds()}). None while the tables are not
     * there yet.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  list<string>  $references  The company's ids for the charges.
     * @param  ReportQuery  $query  The query.
     * @return array<string, ExternalSale>
     */
    private function salesOf(PluginRecord $plugin, array $references, ReportQuery $query): array
    {
        if ($references === [] || ! $this->externalSalesTable->isThere()) {
            return [];
        }
        $sales = [];
        foreach (array_chunk(array_values(array_unique($references)), self::BATCH) as $batch) {
            foreach (ExternalSale::query()->where('plugin_id', $plugin->id)->whereIn('provider_reference', $batch)->where('created_at', '<=', $query->atText())->whereNot(ExternalSales::ledgerHolds('external_sales.plugin_id', 'external_sales.provider_reference'))->get() as $sale) {
                $sales[$sale->provider_reference] = $sale;
            }
        }

        return $sales;
    }

    /**
     * The start of the ledger's reference for a payment of a subscription a plugin's company runs itself
     * ({@see LegacySubscriptionPayments::reference()}), by the plugin's public id, for each plugin that is
     * installed; the company's id for the payment follows it.
     *
     * @param  array<int, PluginRecord>  $plugins  The plugins, by row key.
     * @return array<string, string>
     */
    private function subscriptionPrefixes(array $plugins): array
    {
        $prefixes = [];
        foreach ($plugins as $plugin) {
            $installed = $this->registry->find($plugin->public_id);
            if ($installed !== null) {
                $prefixes[$plugin->public_id] = LegacySubscriptionPayments::reference($installed, '');
            }
        }

        return $prefixes;
    }

    /**
     * The plugins a query asks about, by row key: the one its parameter `pluginId` names, or every one.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<int, PluginRecord>
     */
    private function plugins(ReportQuery $query): array
    {
        $only = $query->parameter('pluginId');
        $records = PluginRecord::query()->orderBy('id');
        if ($only !== null) {
            $records->where('public_id', $only);
        }

        return $records->get()->keyBy('id')->all();
    }

    /**
     * Some people, by row key.
     *
     * @param  list<int>  $keys  Their row keys.
     * @return array<int, Person>
     */
    private function people(array $keys): array
    {
        return $keys === [] ? [] : Person::query()->whereIn('id', array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }

    /**
     * The last moment before a query's first day, in the organization's time zone, written as compared.
     *
     * @param  ReportQuery  $query  The query.
     */
    private function startOf(ReportQuery $query): string
    {
        return $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'))->format(self::MOMENT_FORMAT);
    }
}
