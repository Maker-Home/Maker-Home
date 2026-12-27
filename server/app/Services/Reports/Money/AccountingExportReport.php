<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Contracts\Reports\DownloadableReport;
use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\ReadIn\ExternalSale;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\PayerLegalNames;
use App\Support\Ledger\LedgerMovement;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;

/**
 * The accounting file (PAY-15, PAY-69, REP-1): one row for each amount of a payment, a refund, a payout of credit
 * or a move of credit over a period, the very amounts income by type adds up ({@see LedgerPeriods::movements()}),
 * so its rows of an account and a month add up to that row of income by type. Each names its day, its payer, how
 * it was paid and through which payment company, the system's reference and the payment company's, its invoice,
 * its account and its words. It names no account of the books: a done run is given as a file, and the treasurer
 * maps the columns in the accounting package's own import. It needs the permission to export the accounts and
 * names each payer, so it holds personal data. The payer's legal name is the one its payment keeps, or for an
 * amount of no payment its invoice, as each was made (MEM-13), where that was written for the row's payer; any
 * other amount, a payout of credit or a credit given among them, names the payer's legal name as it is now. The
 * sales read in from a register (PAY-61, PAY-63) are counted with the rest: a row for each amount of a sale and of
 * what was given back of one, as for a payment, with the payment company (its plugin's name), the company's id for
 * the sale, its place as its words, and no invoice, no way of paying and no reference of the system's; its payer
 * is the member the sale belongs to, by their legal name as it is now, or nobody, and then the row is about
 * nobody. Such a row asks the permission that reads those sales ({@see MoneyReportWords::shownWith()}).
 */
final readonly class AccountingExportReport implements DownloadableReport, RowPermissionReport
{
    /**
     * @param  LedgerPeriods  $periods  The ledger over a period.
     * @param  PayerLegalNames  $legalNames  The payer's legal name each invoice and payment keeps.
     * @param  SettingsReader  $settings  The organization's currency, which the totals are in.
     */
    public function __construct(
        private LedgerPeriods $periods,
        private PayerLegalNames $legalNames,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'accountingExport';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Accounting export';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every amount of every payment, refund, payout of credit and move of credit in a period, one row each, with its account, for the accounting package\'s import. Sales made elsewhere, at a register or on an invoice, are counted with the rest.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Day', 'The day the amount counts on: a payment\'s on the day it was received, a refund\'s on the day it went back, a payout of credit\'s on the day it was confirmed, a move of credit on the day it was made.'),
            new ReportNumber('Account', MoneyReportWords::ACCOUNT),
            new ReportNumber('Amount', 'What it added to the account: received above nothing, refunded or moved out below it. '.MoneyReportWords::RECEIVED.' '.MoneyReportWords::REFUNDED.' The rows of an account in a month add up to its net in income by type.'),
            new ReportNumber('Reference', 'The system\'s own reference for the payment, the refund or the payout of credit.'),
            new ReportNumber('Company reference', 'The payment company\'s own id for the charge or the refund, where it gave one; for a sale at a register and what was given back of it, the company\'s id for the sale.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('day', 'Day', ReportColumnType::Date, VisibilityClass::Money),
            new ReportColumn('payer', 'Payer', ReportColumnType::Text),
            new ReportColumn('payerLegalName', 'Payer\'s legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('method', 'Method', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('company', 'Payment company', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('reference', 'Reference', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('providerReference', 'Company reference', ReportColumnType::Text, VisibilityClass::Admin),
            new ReportColumn('invoice', 'Invoice', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('account', 'Account', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('words', 'Description', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, VisibilityClass::Money, true),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission to export the accounts.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyAccountingExportView];
    }

    /**
     * The permission a row of the sales read in from a register asks ({@see MoneyReportWords::shownWith()}).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::MoneyExternalSaleView];
    }

    /**
     * It names each payer.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells what its payer paid or was given back.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells nothing beyond the class its rows already ask.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * What every row adds up to: the period's payments less its refunds and payouts of credit, in the
     * organization's currency; null for none. A sale read in another currency is listed with its own and added
     * to no total.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, ?Money>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return ['amount' => MoneyReportWords::addedIn(array_map(static fn (LedgerMovement $movement): Money => $movement->net(), $this->periods->movements($query->from, $query->to)), $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY))];
    }

    /**
     * A row for each amount, in the order of their days and, within a day, as they were written.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $movements = array_slice(array_values(array_filter($this->periods->movements($query->from, $query->to), static fn (LedgerMovement $movement): bool => ! $movement->net()->isZero())), 0, $limit + 1);
        $people = Person::query()->whereIn('id', array_values(array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->payerKey, $movements))))->get()->keyBy('id');
        $sales = ExternalSale::query()->whereIn('id', array_values(array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->externalSaleKey, $movements))))->get()->keyBy('id');
        $payments = Payment::query()->whereIn('id', array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->paymentKey, $movements)))->get()->keyBy('id');
        $refunds = Refund::query()->whereIn('id', array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->refundKey, $movements)))->get()->keyBy('id');
        $fromLines = Credit::query()->whereIn('id', array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->paymentKey === null && $movement->invoiceKey === null ? $movement->creditKey : null, $movements)))
            ->whereNotNull('from_line_id')->pluck('from_line_id', 'id')->all();
        $lineInvoices = InvoiceLine::query()->whereIn('id', array_values($fromLines))->pluck('invoice_id', 'id')->all();
        $invoices = Invoice::query()->whereIn('id', [...array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->invoiceKey, $movements)), ...array_values($lineInvoices)])->get()->keyBy('id');
        $plugins = PluginRecord::query()->whereIn('public_id', $payments->pluck('plugin')->filter()->all())->pluck('name', 'public_id')->all();
        $salePlugins = PluginRecord::query()->whereIn('id', $sales->pluck('plugin_id')->all())->pluck('name', 'id')->all();
        $charges = Charge::query()->whereIn('public_id', $payments->pluck('reference')->all())->pluck('provider_reference', 'public_id')->all();
        $orders = RefundOrder::query()->whereIn('public_id', $refunds->pluck('reference')->all())->pluck('provider_reference', 'public_id')->all();
        $disputes = Dispute::query()->whereIn('id', $refunds->pluck('dispute_id')->filter()->all())->pluck('provider_reference', 'id')->all();
        $payouts = CreditPayout::query()->whereIn('id', array_filter(array_map(static fn (LedgerMovement $movement): ?int => $movement->payoutKey, $movements)))->pluck('credit_payout_order_id', 'id')->all();
        $payoutOrders = CreditPayoutOrder::query()->whereIn('id', array_values($payouts))->get()->keyBy('id');
        $rows = [];
        foreach ($movements as $movement) {
            if ($movement->isOutside()) {
                $sale = $sales->get($movement->externalSaleKey);
                if ($sale instanceof ExternalSale) {
                    $rows[] = self::outsideRow($movement, $sale, $movement->payerKey === null ? null : $people->get($movement->payerKey), $salePlugins[$sale->plugin_id] ?? null);
                }

                continue;
            }
            $person = $movement->payerKey === null ? null : $people->get($movement->payerKey);
            if (! $person instanceof Person) {
                continue;
            }
            $payment = $movement->paymentKey === null ? null : $payments->get($movement->paymentKey);
            $refund = $movement->refundKey === null ? null : $refunds->get($movement->refundKey);
            $payment = $payment instanceof Payment ? $payment : null;
            $refund = $refund instanceof Refund ? $refund : null;
            $payout = $movement->payoutKey === null ? null : $payoutOrders->get($payouts[$movement->payoutKey] ?? 0);
            $payout = $payout instanceof CreditPayoutOrder ? $payout : null;
            $rows[] = new ReportRowValues($person->publicId(), [
                'day' => $movement->day,
                'payer' => $person->display_name,
                'payerLegalName' => $this->legalNameOf($payment, $movement->invoiceKey ?? ($lineInvoices[$fromLines[$movement->creditKey ?? 0] ?? 0] ?? null), $invoices->all(), $person),
                'method' => $payment !== null ? MoneyReportWords::method($payment->method) : ($payout === null ? null : MoneyReportWords::method($payout->method)),
                'company' => $payment?->plugin === null ? null : ($plugins[$payment->plugin] ?? null),
                'reference' => $refund !== null ? $refund->reference : ($payment !== null ? $payment->reference : $payout?->public_id),
                'providerReference' => self::providerReference($payment, $refund, $charges, $orders, $disputes),
                'invoice' => $movement->invoiceKey === null ? null : $invoices->get($movement->invoiceKey)?->public_id,
                'account' => MoneyReportWords::account($movement),
                'words' => $movement->words,
                'amount' => $movement->net(),
            ]);
        }

        return $rows;
    }

    /**
     * The row of an amount of a sale read in, or of what was given back of one: about its member, or about
     * nobody where it belongs to nobody or its member is not on file.
     *
     * @param  LedgerMovement  $movement  The amount.
     * @param  ExternalSale  $sale  The sale it is of.
     * @param  ?Person  $person  The member it belongs to; null for nobody.
     * @param  ?string  $company  The name of the plugin that reported it.
     */
    private static function outsideRow(LedgerMovement $movement, ExternalSale $sale, ?Person $person, ?string $company): ReportRowValues
    {
        return new ReportRowValues($person?->publicId(), [
            'day' => $movement->day,
            'payer' => $person?->display_name,
            'payerLegalName' => $person?->legal_name,
            'method' => null,
            'company' => $company,
            'reference' => null,
            'providerReference' => $sale->provider_reference,
            'invoice' => null,
            'account' => MoneyReportWords::account($movement),
            'words' => $movement->words,
            'amount' => $movement->net(),
        ], shownWith: MoneyReportWords::shownWith($movement));
    }

    /**
     * The payer's legal name an amount gives: the one its payment keeps, or, for an amount of no payment,
     * the one the invoice it is of keeps; each only if written for the row's payer. Otherwise,
     * and for an amount of neither, the payer's legal name as it is now.
     *
     * @param  ?Payment  $payment  The payment it is of; null for none.
     * @param  ?int  $invoiceKey  The row key of the invoice it is of: its line's, or the line's its credit came from; null for none.
     * @param  array<int, Invoice>  $invoices  The invoices of the rows, by row key.
     * @param  Person  $person  The payer.
     */
    private function legalNameOf(?Payment $payment, ?int $invoiceKey, array $invoices, Person $person): string
    {
        if ($payment !== null) {
            return $this->legalNames->keptFor($payment, $person) ?? $person->legal_name;
        }
        $invoice = $invoiceKey === null ? null : ($invoices[$invoiceKey] ?? null);

        return ($invoice === null ? null : $this->legalNames->keptFor($invoice, $person)) ?? $person->legal_name;
    }

    /**
     * The payment company's own id for what an amount is of: for a refund, the refund's for one
     * ordered here, or the dispute's it answers; for a payment, the charge's.
     *
     * @param  ?Payment  $payment  The payment it is of; null for none.
     * @param  ?Refund  $refund  The refund it is of; null for none.
     * @param  array<string, ?string>  $charges  The company's id of each charge, by the charge's public id.
     * @param  array<string, ?string>  $orders  The company's id of each refund ordered here, by the order's public id.
     * @param  array<int, string>  $disputes  The company's id of each dispute, by row key.
     */
    private static function providerReference(?Payment $payment, ?Refund $refund, array $charges, array $orders, array $disputes): ?string
    {
        if ($refund !== null) {
            return $orders[$refund->reference] ?? ($refund->dispute_id === null ? null : ($disputes[$refund->dispute_id] ?? null));
        }

        return $payment === null ? null : ($charges[$payment->reference] ?? null);
    }
}
