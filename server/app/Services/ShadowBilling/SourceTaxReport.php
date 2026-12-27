<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;

/**
 * What the import source taxes, declared as a report (MIG-40, REP-3): for the invoices an
 * import brought that the source raised in a period, each type of line with each tax on it, by the tax's
 * name and rate, how many lines bore it and what it came to; and the lines of each type that bore none.
 * So whatever the source taxes is seen before any membership is switched, and nothing becomes taxed or
 * untaxed by accident of moving. It needs the permission to read shadow billing, and its rows name nobody.
 */
final readonly class SourceTaxReport implements ReportDefinition
{
    /** The most invoices read at once. */
    private const int CHUNK = 500;

    /**
     * @param  MembershipDays  $days  The organization's days.
     * @param  SettingsReader  $settings  The organization's currency, which every brought invoice is in.
     */
    public function __construct(
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'sourceTax';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Tax at the import source';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For the invoices the import source raised in a period, each type of line with each tax on it, its rate, how many lines bore it and what it came to, and the lines that bore no tax.';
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
            new ReportNumber('Lines', 'The lines of the invoices an import brought, raised at the source in the period, of the type, that bore the tax, or no tax where none is named. A line with two taxes is counted under each.'),
            new ReportNumber('Price before tax', 'What those lines come to before tax, as the source priced them.'),
            new ReportNumber('Tax', 'The tax\'s name and rate, as the source wrote them on the line.'),
            new ReportNumber('Tax amount', 'What the tax added to those lines, as the source worked it out.'),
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
            new ReportColumn('lineType', 'Type of line', ReportColumnType::Text),
            new ReportColumn('taxName', 'Tax', ReportColumnType::Text),
            new ReportColumn('rate', 'Rate', ReportColumnType::Text),
            new ReportColumn('lines', 'Lines', ReportColumnType::Integer),
            new ReportColumn('beforeTax', 'Price before tax', ReportColumnType::Money),
            new ReportColumn('tax', 'Tax amount', ReportColumnType::Money, totaled: true),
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
     * The permission to read shadow billing.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyBillerSwitchView];
    }

    /**
     * Its rows name nobody.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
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
     * A row names nobody, so it tells nothing of a person.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells nothing more.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The tax over the period; null where no line was brought.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, ?Money>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $total = null;
        foreach ($this->groups($query) as $group) {
            $total = $total === null ? $group['tax'] : $total->plus($group['tax']);
        }

        return ['tax' => $total];
    }

    /**
     * A row for each type of line, tax and rate, in the order of the types, then the taxes' names and rates,
     * the lines with no tax first.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ($this->groups($query) as $group) {
            $rows[] = new ReportRowValues(null, [
                'lineType' => self::typeWords($group['type']),
                'taxName' => $group['name'],
                'rate' => $group['rate'] === null ? null : self::rateWords($group['rate']),
                'lines' => $group['lines'],
                'beforeTax' => $group['beforeTax'],
                'tax' => $group['tax'],
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The lines of the period's brought invoices, grouped by type, tax name and rate, each added from nothing in the organization's currency, so a line in another throws.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<array{type: InvoiceLineType, name: ?string, rate: ?int, lines: int, beforeTax: Money, tax: Money}>
     */
    private function groups(ReportQuery $query): array
    {
        $groups = [];
        $nothing = new Money(0, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
        Invoice::query()->where('brought_by_import', true)
            ->where('raised_at', '>', $this->days->momentOf(Term::addDays($query->from, -1)))
            ->where('raised_at', '<=', $this->days->momentOf($query->to))
            ->orderBy('id')->select(['id', 'currency'])
            ->chunkById(self::CHUNK, static function (iterable $invoices) use (&$groups, $nothing): void {
                $currencies = [];
                foreach ($invoices as $invoice) {
                    $currencies[$invoice->id] = $invoice->currency;
                }
                $lines = InvoiceLine::query()->whereIn('invoice_id', array_keys($currencies))->orderBy('id')->get(['id', 'invoice_id', 'type', 'amount']);
                $taxes = [];
                foreach (InvoiceLineTax::query()->whereIn('invoice_line_id', $lines->modelKeys())->orderBy('id')->get(['invoice_line_id', 'name', 'rate_millionths', 'amount']) as $tax) {
                    $taxes[$tax->invoice_line_id][] = $tax;
                }
                foreach ($lines as $line) {
                    $currency = $currencies[$line->invoice_id];
                    foreach ($taxes[$line->id] ?? [null] as $tax) {
                        $key = implode("\0", [$line->type->value, $tax->name ?? '', $tax === null ? '' : (string) $tax->rate_millionths]);
                        $groups[$key] ??= ['type' => $line->type, 'name' => $tax?->name, 'rate' => $tax?->rate_millionths, 'lines' => 0, 'beforeTax' => $nothing, 'tax' => $nothing];
                        $groups[$key]['lines']++;
                        $groups[$key]['beforeTax'] = $groups[$key]['beforeTax']->plus(new Money($line->amount, $currency));
                        $groups[$key]['tax'] = $groups[$key]['tax']->plus(new Money($tax === null ? 0 : $tax->amount, $currency));
                    }
                }
            });
        $order = array_map(static fn (InvoiceLineType $type): string => $type->value, InvoiceLineType::cases());
        usort($groups, static fn (array $one, array $other): int => [array_search($one['type']->value, $order, true), $one['name'] ?? '', $one['rate'] ?? -1]
            <=> [array_search($other['type']->value, $order, true), $other['name'] ?? '', $other['rate'] ?? -1]);

        return $groups;
    }

    /**
     * A type of line in words.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    private static function typeWords(InvoiceLineType $type): string
    {
        return match ($type) {
            InvoiceLineType::MembershipTerm => 'Membership',
            InvoiceLineType::ItemTerm => 'Service',
            InvoiceLineType::ClassSeat => 'Class seat',
            InvoiceLineType::MaterialsFee => 'Materials fee',
            InvoiceLineType::Donation => 'Donation',
            InvoiceLineType::Fee => 'Fee',
            InvoiceLineType::PlanChangeCredit => 'Plan change credit',
            InvoiceLineType::PlanChangeCharge => 'Plan change charge',
        };
    }

    /**
     * A rate in millionths, as a percentage: 75000 is 7.5%.
     *
     * @param  int  $millionths  The rate.
     */
    private static function rateWords(int $millionths): string
    {
        $percent = rtrim(rtrim(number_format($millionths / 10000, 4, '.', ''), '0'), '.');

        return $percent.'%';
    }
}
