<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginWork;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\ReadIn\ReadInType;
use App\Enums\ReadIn\ReconciliationDifferenceType;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\ReadIn\OutsideSale;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutCharge;
use App\Services\Integrations\PluginRegistry;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Services\PaymentReports\KeptPaymentReports;
use App\Support\Memberships\Money;
use App\Support\ReadIn\ReconciledPayout;
use App\Support\ReadIn\ReconciliationDifference;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;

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
        ReconciliationDifferenceType::NotPaidOut->value,
        ReconciliationDifferenceType::ReportUnmatched->value,
        ReconciliationDifferenceType::ReportContradicts->value,
    ];

    /**
     * @param  PluginRegistry  $registry  The payment plugins in use, and what each declares.
     * @param  ReadInMarks  $marks  How far each plugin's payouts are read.
     * @param  KeptPaymentReports  $kept  The reports that matched no charge.
     * @param  MembershipDays  $days  The days of the organization's time zone.
     * @param  OutsideSalesTable  $outsideSalesTable  Whether the tables of the sales read in are there yet.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ReadInMarks $marks,
        private KeptPaymentReports $kept,
        private MembershipDays $days,
        private OutsideSalesTable $outsideSalesTable,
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
            foreach (PayoutCharge::query()->whereIn('payout_id', $keys)->orderBy('position')->get(['payout_id', 'company_reference']) as $charge) {
                $charges[$charge->payout_id][] = $charge->company_reference;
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
            $onLedger = 0;
            foreach ($charges[$payout->id] ?? [] as $reference) {
                $found = $matched[$payout->plugin_id][$reference] ?? null;
                if ($found === null) {
                    $unmatched[] = $reference;
                } elseif ($found->currency === $payout->currency) {
                    $onLedger += $found->amount;
                }
            }
            $reconciled[] = new ReconciledPayout($payout, $this->days->dayOf($payout->paid_out_at), $plugins[$payout->plugin_id]->name, $unmatched, count($charges[$payout->id] ?? []), $onLedger);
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
        $differences = [...$this->ofPlugins($plugins, $query), ...$this->ofPayouts($query), ...$this->notPaidOut($plugins, $query), ...$this->unmatchedReports($plugins, $query), ...$this->contradictingReports($plugins, $query)];
        $order = array_flip(self::TYPE_ORDER);
        usort($differences, static fn (ReconciliationDifference $one, ReconciliationDifference $other): int => [$one->day !== null, $one->day, $order[$one->type->value], $one->companyReference]
            <=> [$other->day !== null, $other->day, $order[$other->type->value], $other->companyReference]);

        return $differences;
    }

    /**
     * Each plugin in use that reports no payouts, and each that does whose payouts are not read up to the
     * period's end.
     *
     * @param  array<int, PluginRecord>  $plugins  The plugins asked about, by row key.
     * @param  ReportQuery  $query  The query.
     * @return list<ReconciliationDifference>
     */
    private function ofPlugins(array $plugins, ReportQuery $query): array
    {
        $differences = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface, PluginWork::New) as $plugin) {
            if ($plugin->recordId === null || ! isset($plugins[$plugin->recordId])) {
                continue;
            }
            if (! $plugin->can(PaymentAbility::ReportsSettlements)) {
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::NotReported, null, $plugin->name());

                continue;
            }
            $readUntil = $this->marks->readUntil($plugin->recordId, ReadInType::Payouts);
            if ($readUntil === null || $readUntil < $query->at) {
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::ReadingBehind, $readUntil === null ? null : $this->days->dayOf($readUntil), $plugin->name());
            }
        }

        return $differences;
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
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::AmountDiffers, $day, $reconciled->pluginName, $reconciled->payout->company_reference,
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
     * @param  array<int, PluginRecord>  $plugins  The plugins asked about, by row key.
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
                ->whereNotNull('company_reference')->pluck('company_reference', 'public_id')->all();
            foreach ($inChunk as $payment) {
                $start = $prefixes[(string) $payment->plugin] ?? null;
                if ($start !== null && str_starts_with($payment->reference, $start) && strlen($payment->reference) > strlen($start)) {
                    $charges[$payment->reference] ??= substr($payment->reference, strlen($start));
                }
            }
            $paidOut = [];
            foreach ($byPublicId as $plugin) {
                $references = array_values(array_filter(array_map(static fn (Payment $payment): ?string => $payment->plugin === $plugin->public_id ? ($charges[$payment->reference] ?? null) : null, $inChunk)));
                foreach (PayoutCharge::query()->join('payouts', 'payouts.id', '=', 'payout_charges.payout_id')->where('payouts.plugin_id', $plugin->id)
                    ->where('payouts.created_at', '<=', $query->atText())->whereIn('payout_charges.company_reference', $references)
                    ->pluck('payout_charges.company_reference')->all() as $reference) {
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
                $differences[] = new ReconciliationDifference(ReconciliationDifferenceType::ReportUnmatched, $this->days->dayOf($report->at), $plugin->name, $report->companyReference, reportedAmount: $report->amount);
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
            $differences[] = $this->contradiction($charge->reported_at, $plugins[$charge->plugin_id], $charge->company_reference, $payment, $payer, $payment === null ? null : new Money($payment->amount, $payment->currency));
        }
        foreach ($orders as $order) {
            $payment = $byKey[$order->payment_id] ?? null;
            $differences[] = $this->contradiction($order->reported_at, $plugins[$order->plugin_id], $order->company_reference, $payment instanceof Payment ? $payment : null, $payers[$order->person_id] ?? null, new Money($order->amount, $order->currency));
        }

        return $differences;
    }

    /**
     * One report that contradicts how a charge or a refund was settled here.
     *
     * @param  ?\DateTimeInterface  $reportedAt  When the report came, which a contradicted one always has.
     * @param  PluginRecord  $plugin  The plugin.
     * @param  ?string  $companyReference  The company's id for the charge or the refund.
     * @param  ?Payment  $payment  The payment here; null for none.
     * @param  ?Person  $payer  Who paid it; null for none.
     * @param  ?Money  $ledgerAmount  What the ledger has of it.
     */
    private function contradiction(?\DateTimeInterface $reportedAt, PluginRecord $plugin, ?string $companyReference, ?Payment $payment, ?Person $payer, ?Money $ledgerAmount): ReconciliationDifference
    {
        return new ReconciliationDifference(ReconciliationDifferenceType::ReportContradicts, $reportedAt === null ? null : $this->days->dayOf($reportedAt), $plugin->name, $companyReference,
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
            $charges = Charge::query()->where('plugin_id', $plugin->id)->whereIn('company_reference', $batch)->pluck('company_reference', 'public_id')->all();
            foreach (Payment::query()->whereIn('reference', array_keys($charges))->where('created_at', '<=', $query->atText())->get() as $payment) {
                $payments[(string) $charges[$payment->reference]] = $payment;
            }
            $imported = ImportedPaymentDetail::query()->whereIn('company_reference', $batch)->pluck('company_reference', 'payment_id')->all();
            foreach (Payment::query()->whereIn('id', array_keys($imported))->where('created_at', '<=', $query->atText())->get() as $payment) {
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
                ->where('created_at', '<=', $query->atText())->get() as $payment) {
                $payments[$subscribed[$payment->reference]] ??= $payment;
            }
        }

        return $payments;
    }

    /**
     * The sales read in of some charges a plugin's payouts carried, by the company's id for the charge:
     * those the plugin reported as taken at the company's own register, read in by the query's moment,
     * and not held by the ledger now ({@see OutsideSales::ledgerHolds()}). None while the tables are not
     * there yet.
     *
     * @param  PluginRecord  $plugin  The plugin.
     * @param  list<string>  $references  The company's ids for the charges.
     * @param  ReportQuery  $query  The query.
     * @return array<string, OutsideSale>
     */
    private function salesOf(PluginRecord $plugin, array $references, ReportQuery $query): array
    {
        if ($references === [] || ! $this->outsideSalesTable->isThere()) {
            return [];
        }
        $sales = [];
        foreach (array_chunk(array_values(array_unique($references)), self::BATCH) as $batch) {
            foreach (OutsideSale::query()->where('plugin_id', $plugin->id)->whereIn('company_reference', $batch)->where('created_at', '<=', $query->atText())->whereNot(OutsideSales::ledgerHolds('outside_sales.plugin_id', 'outside_sales.company_reference'))->get() as $sale) {
                $sales[$sale->company_reference] = $sale;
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
