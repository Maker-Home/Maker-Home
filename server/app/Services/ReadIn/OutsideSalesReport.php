<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\ReadIn\OutsideSaleChannel;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\ReadIn\OutsideSale;
use App\Models\ReadIn\OutsideSaleRefund;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sales made at a payment company outside this system, at its own register or on one of its own
 * invoices, declared as a report for the treasurer (docs/design.md PAY-61, PAY-63, PAY-64, PAY-18, REP-1):
 * each sale taken on a day of a period, and each refund of one given back on a day of it, on the day it
 * went back, with the payment company, the place, the channel, the member it belongs to where one matched,
 * and its amount, tax and donation, a refund's below nothing. A run may keep to one channel. A run for a
 * past period shows only what was read by its end. It is worked out from the sales read in each time it is
 * run; nothing of it is stored. A row may name a person, so it holds personal data, and a row tells what
 * its person paid, which is of the class `money` (SEC-10).
 */
final readonly class OutsideSalesReport implements ReportDefinition
{
    /** The parameter that keeps the rows to one channel. */
    private const string CHANNEL = 'channel';

    /** The columns of money, each totaled, each currency apart. */
    private const array MONEY_COLUMNS = ['amount', 'tax', 'donation'];

    /**
     * @param  OutsideSalesTable  $table  Whether the sales' tables are there yet.
     */
    public function __construct(private OutsideSalesTable $table) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'outsideSales';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Sales made elsewhere';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The sales made outside the member system, at a payment company\'s own register or on its own invoices, read in from the payment company. They are never dues and pay no invoice of the member system. Money given back counts on the day it went back.';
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
            new ReportNumber('Sale', 'A payment taken at the payment company outside the member system, as the company reported it and the system read it, on the day it was taken. A payment the member system itself took there is a payment of the ledger, and is not a sale here.'),
            new ReportNumber('Refund', 'What was given back of a sale, on the day it went back, below nothing. A sale given back in parts has a refund for each part the system read.'),
            new ReportNumber('Channel', 'Where the sale was made: Register, at the payment company\'s own register, or Invoice, on an invoice the payment company sent and was paid on.'),
            new ReportNumber('Person', 'The member the sale belongs to, where the payment company knew its customer\'s email address and exactly one member is on file for it. Most sales made elsewhere belong to nobody.'),
            new ReportNumber('Tax', 'The tax the payment company collected, where it reports it.'),
            new ReportNumber('Donation', 'What of the sale was a donation, as the payment plugin\'s settings name the items that are donations.'),
        ];
    }

    /**
     * One channel, to keep the rows to.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter(self::CHANNEL, 'Only the sales made on this channel, and what was given back of them.', array_map(static fn (OutsideSaleChannel $channel): string => $channel->value, OutsideSaleChannel::cases()))];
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
            new ReportColumn('day', 'Date', ReportColumnType::Date, VisibilityClass::Money),
            new ReportColumn('company', 'Payment company', ReportColumnType::Text),
            new ReportColumn('place', 'Place', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('channel', 'Channel', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('tax', 'Tax', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('donation', 'Donation', ReportColumnType::Money, VisibilityClass::Money, true),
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
     * The permission that views the sales taken outside.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyOutsideSaleView];
    }

    /**
     * A row may name the member a sale belongs to.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light: a period's sales made elsewhere are few.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells what its person paid and was given back.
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
     * The totals of its columns of money over every sale and refund of the period, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $sums = [];
        foreach ($this->found($query, null) as $row) {
            foreach (self::MONEY_COLUMNS as $column) {
                if ($row[$column] !== null) {
                    $sums[$column][$row['currency']] = ($sums[$column][$row['currency']] ?? 0) + $row[$column];
                }
            }
        }
        $totals = [];
        foreach (self::MONEY_COLUMNS as $column) {
            $byCurrency = $sums[$column] ?? [];
            ksort($byCurrency);
            $totals[$column] = array_map(static fn (string $currency, int $amount): Money => new Money($amount, $currency), array_keys($byCurrency), array_values($byCurrency));
        }

        return $totals;
    }

    /**
     * The sales and refunds of the period in the order of their days, and on one day in the order they
     * happened.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $found = array_slice($this->found($query, $limit + 1), 0, $limit + 1);
        $keys = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => $row['personKey'], $found), static fn (?int $key): bool => $key !== null)));
        $people = $keys === [] ? collect() : Person::query()->whereIn('id', $keys)->get()->keyBy('id');
        $plugins = PluginRecord::query()->whereIn('id', array_values(array_unique(array_map(static fn (array $row): int => $row['pluginKey'], $found))))->pluck('name', 'id');
        $rows = [];
        foreach ($found as $row) {
            $person = $row['personKey'] === null ? null : $people->get($row['personKey']);
            $person = $person instanceof Person ? $person : null;
            $cells = [
                'day' => $row['day'],
                'company' => (string) $plugins->get($row['pluginKey'], ''),
                'place' => $row['place'],
                'channel' => $row['channel']->words(),
                'type' => $row['type'],
                'person' => $person?->display_name,
            ];
            foreach (self::MONEY_COLUMNS as $column) {
                $cells[$column] = $row[$column] === null ? null : new Money($row[$column], $row['currency']);
            }
            $rows[] = new ReportRowValues($person?->publicId(), $cells);
        }

        return $rows;
    }

    /**
     * The rows before their people and payment companies are named: each sale taken on a day of the
     * period and each refund given back on one, read by the query's moment, of the channel the query keeps
     * to where it keeps to one. A sale the ledger holds now is left out, with its refunds
     * ({@see OutsideSales::ledgerHolds()}).
     *
     * @param  ReportQuery  $query  The period.
     * @param  ?int  $limit  The most of each type read; null for every one.
     * @return list<array{day: string, at: string, order: int, type: string, pluginKey: int, place: ?string, channel: OutsideSaleChannel, personKey: ?int, currency: string, amount: int, tax: ?int, donation: ?int}>
     */
    private function found(ReportQuery $query, ?int $limit): array
    {
        if (! $this->table->isThere()) {
            return [];
        }
        $at = $query->atText();
        $notOnLedger = OutsideSales::ledgerHolds('outside_sales.plugin_id', 'outside_sales.company_reference');
        $channel = OutsideSaleChannel::tryFrom((string) $query->parameter(self::CHANNEL));
        /** @param  Builder<OutsideSale>  $sales */
        $ofChannel = static function (Builder $sales) use ($channel): void {
            if ($channel !== null) {
                $sales->where('outside_sales.channel', $channel->value);
            }
        };
        $sales = OutsideSale::query()->whereBetween('sold_on', [$query->from, $query->to])->where('created_at', '<=', $at)->whereNot($notOnLedger)->where($ofChannel)->orderBy('sold_at')->orderBy('id');
        $refunds = OutsideSaleRefund::query()->whereBetween('refunded_on', [$query->from, $query->to])->where('created_at', '<=', $at)
            ->whereIn('outside_sale_id', OutsideSale::query()->select('outside_sales.id')->whereNot($notOnLedger)->where($ofChannel))->orderBy('refunded_at')->orderBy('id');
        if ($limit !== null) {
            $sales->limit($limit);
            $refunds->limit($limit);
        }
        $found = [];
        foreach ($sales->get() as $sale) {
            $found[] = self::saleRow($sale, $sale->sold_on, $sale->sold_at->utc()->format('Y-m-d H:i:s.u'), 'Sale', 1);
        }
        $refunded = $refunds->get();
        $ofRefunds = OutsideSale::query()->whereIn('id', $refunded->pluck('outside_sale_id')->all())->get()->keyBy('id');
        foreach ($refunded as $refund) {
            $sale = $ofRefunds->get($refund->outside_sale_id);
            if (! $sale instanceof OutsideSale) {
                continue;
            }
            $found[] = [
                ...self::saleRow($sale, $refund->refunded_on, $refund->refunded_at->utc()->format('Y-m-d H:i:s.u'), 'Refund', 2),
                'amount' => -$refund->amount,
                'tax' => $refund->tax === null ? null : -$refund->tax,
                'donation' => $refund->donation === null ? null : -$refund->donation,
            ];
        }
        usort($found, static fn (array $one, array $other): int => [$one['day'], $one['at'], $one['order']] <=> [$other['day'], $other['at'], $other['order']]);

        return $found;
    }

    /**
     * A row of a sale, on a day and at a moment.
     *
     * @param  OutsideSale  $sale  The sale.
     * @param  string  $day  The row's day, `Y-m-d`.
     * @param  string  $at  The row's moment in UTC, as compared.
     * @param  string  $type  `Sale` or `Refund`.
     * @param  int  $order  Its order among rows of the same moment: a sale before its refund.
     * @return array{day: string, at: string, order: int, type: string, pluginKey: int, place: ?string, channel: OutsideSaleChannel, personKey: ?int, currency: string, amount: int, tax: ?int, donation: ?int}
     */
    private static function saleRow(OutsideSale $sale, string $day, string $at, string $type, int $order): array
    {
        return [
            'day' => $day,
            'at' => $at,
            'order' => $order,
            'type' => $type,
            'pluginKey' => $sale->plugin_id,
            'place' => $sale->place,
            'channel' => $sale->channel,
            'personKey' => $sale->person_id,
            'currency' => $sale->currency,
            'amount' => $sale->amount,
            'tax' => $sale->tax,
            'donation' => $sale->donation,
        ];
    }
}
