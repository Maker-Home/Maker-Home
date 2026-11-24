<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Reports\RowPermissionReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeEvent;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerLegalNames;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * Refunds and disputes (docs/design.md REP-4, REP-1, PAY-10, D310): every refund given back in a period,
 * on the day it went back ({@see LedgerPeriods::refunds()}), with the dispute it answers where it answers
 * one; then every dispute still open at the period's end that no refund answers. It needs the permission
 * that lists the payments and names each payer, so it holds personal data. A row tells what its payer
 * paid and was given back, which is of the class `money` (SEC-10).
 *
 * What was given back of a sale read in from a register (PAY-61) is a refund of its own among the rest, on
 * the day it went back ({@see LedgerPeriods::outsideSales()}), of the type "Refund at a register", or
 * "Refund of an invoice paid elsewhere" for one paid on the payment company's own invoice (PAY-64), with
 * the place the sale was taken as its reason and no payment or reference of the system's. It is about the
 * member the sale belongs to, or about nobody, and asks the permission that reads those sales.
 */
final readonly class RefundsAndDisputesReport implements ReportDefinition, RowPermissionReport
{
    /**
     * @param  LedgerPeriods  $periods  The refunds of a period.
     * @param  LedgerReader  $reader  What each refund gave back.
     * @param  MembershipDays  $days  The organization's days.
     * @param  PayerLegalNames  $legalNames  The payer's legal name each payment keeps.
     */
    public function __construct(
        private LedgerPeriods $periods,
        private LedgerReader $reader,
        private MembershipDays $days,
        private PayerLegalNames $legalNames,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'refundsAndDisputes';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Refunds and disputes';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every refund given back in a period, with the dispute it answers, and every dispute still open at the end of the period. Sales made elsewhere, at a register or on an invoice, are counted with the rest.';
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
            new ReportNumber('Day', 'For a refund, the day it went back: as an admin recorded it, as the payment company said for one ordered here, and otherwise the day it was recorded. For a dispute, the day it was opened.'),
            new ReportNumber('Refunded', 'What the refund gave back in all: of lines, of credit, and what neither could take.'),
            new ReportNumber('Dispute', 'The payment company\'s own id for the dispute, and its status at the end of the period: Open, Won or Lost.'),
            new ReportNumber('Disputed', 'The amount the payment company last named for an open dispute.'),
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
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('payer', 'Payer', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('payerLegalName', 'Payer\'s legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('payment', 'Payment', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('reference', 'Reference', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('reason', 'Reason', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('refunded', 'Refunded', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('dispute', 'Dispute', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('disputeStatus', 'Dispute status', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('disputed', 'Disputed', ReportColumnType::Money, VisibilityClass::Money, true),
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
     * The permission that lists the payments.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentView];
    }

    /**
     * The permission a row of a refund at a register asks.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::MoneyOutsideSaleView];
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
     * A row tells what its payer paid and was given back.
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
     * What was refunded, and what the open disputes name, over the period, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $sums = ['refunded' => [], 'disputed' => []];
        foreach ($this->found($query) as $row) {
            foreach (['refunded', 'disputed'] as $column) {
                if ($row[$column] instanceof Money) {
                    $sums[$column][$row[$column]->currency] = ($sums[$column][$row[$column]->currency] ?? 0) + $row[$column]->amount;
                }
            }
        }

        return array_map(static fn (array $byCurrency): array => MoneyReportWords::totals($byCurrency), $sums);
    }

    /**
     * The refunds in the order of their days, then the open disputes in the order they were opened.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $found = array_slice($this->found($query), 0, $limit + 1);
        $people = Person::query()->whereIn('id', array_values(array_filter(array_map(static fn (array $row): ?int => $row['personKey'], $found))))->get()->keyBy('id');
        $rows = [];
        foreach ($found as $row) {
            $person = $row['personKey'] === null ? null : $people->get($row['personKey']);
            if (! $person instanceof Person && ! $row['outside']) {
                continue;
            }
            $person = $person instanceof Person ? $person : null;
            $paidBy = $row['paidBy'];
            $outside = $row['outside'];
            unset($row['paidBy'], $row['outside']);
            $cells = [];
            foreach ($this->columns() as $column) {
                $cells[$column->key] = match ($column->key) {
                    'payer' => $person?->display_name,
                    'payerLegalName' => $person === null ? null : ($paidBy === null ? $person->legal_name : $this->legalNames->keptFor($paidBy, $person)),
                    default => $row[$column->key],
                };
            }
            $rows[] = new ReportRowValues($person?->publicId(), $cells, shownWith: $outside ? Permission::MoneyOutsideSaleView : null);
        }

        return $rows;
    }

    /**
     * The rows before their payers are named, each with the payment it is of, whose payer's legal name it
     * gives: the payment refunded, or the payment of the charge disputed; null for a dispute of a charge
     * that paid nothing, which names its person's legal name as it is now, since no payment holds one, and
     * for what was given back of a sale read in, whose member, where it has one, is named so too. The
     * refunds of the ledger and of the sales read in are in the order of their days, the ledger's first
     * on a day.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<array{personKey: ?int, paidBy: ?Payment, outside: bool, day: string, type: string, payment: ?string, reference: ?string, reason: ?string, refunded: ?Money, dispute: ?string, disputeStatus: ?string, disputed: ?Money}>
     */
    private function found(ReportQuery $query): array
    {
        $at = $query->at->format('Y-m-d H:i:s.uP');
        $refunds = $this->periods->refunds($query->from, $query->to);
        $payments = Payment::query()->whereIn('id', array_map(static fn (array $one): int => $one['refund']->payment_id, $refunds))->get()->keyBy('id');
        $answered = Refund::query()->whereNotNull('dispute_id')->where('created_at', '<=', $at)->pluck('dispute_id')->all();
        $opened = DisputeEvent::query()->where('state', PaymentDisputeState::Opened->value)->where('created_at', '<=', $at)->select('dispute_id');
        $disputes = Dispute::query()->where(static fn (Builder $query): Builder => $query->whereIn('id', array_filter(array_map(static fn (array $one): ?int => $one['refund']->dispute_id, $refunds)))->orWhereIn('id', $opened))
            ->where('created_at', '<=', $at)->orderBy('id')->get()->keyBy('id');
        $events = DisputeEvent::query()->whereIn('dispute_id', $disputes->keys()->all())->where('created_at', '<=', $at)->orderBy('happened_at')->orderBy('id')->get()->groupBy('dispute_id');
        $charges = Charge::query()->whereIn('id', $disputes->pluck('charge_id')->all())->get()->keyBy('id');
        $paidBy = Payment::query()->whereIn('reference', $charges->pluck('public_id')->all())->get()->keyBy('reference');

        $found = [];
        foreach ($refunds as ['refund' => $refund, 'day' => $day]) {
            $payment = $payments->get($refund->payment_id);
            if (! $payment instanceof Payment) {
                continue;
            }
            $dispute = $refund->dispute_id === null ? null : $disputes->get($refund->dispute_id);
            $lastOf = $dispute instanceof Dispute ? $events->get($dispute->id, collect())->last() : null;
            $found[] = [
                'personKey' => $payment->payer_person_id,
                'paidBy' => $payment,
                'outside' => false,
                'day' => $day,
                'type' => 'Refund',
                'payment' => $payment->reference,
                'reference' => $refund->reference,
                'reason' => $refund->reason,
                'refunded' => new Money($this->reader->refundTotal($refund), $payment->currency),
                'dispute' => $dispute?->company_reference,
                'disputeStatus' => $lastOf instanceof DisputeEvent ? self::status($lastOf) : null,
                'disputed' => null,
            ];
        }
        foreach ($this->periods->outsideSales($query->from, $query->to)['refunds'] as ['refund' => $given, 'sale' => $sale]) {
            $found[] = [
                'personKey' => $sale->person_id,
                'paidBy' => null,
                'outside' => true,
                'day' => $given->refunded_on,
                'type' => LedgerPeriods::outsideWords($sale->channel, false),
                'payment' => null,
                'reference' => null,
                'reason' => $sale->place,
                'refunded' => new Money($given->amount, $sale->currency),
                'dispute' => null,
                'disputeStatus' => null,
                'disputed' => null,
            ];
        }
        usort($found, static fn (array $one, array $other): int => $one['day'] <=> $other['day']);
        $open = [];
        foreach ($disputes as $dispute) {
            $list = $events->get($dispute->id, collect());
            $last = $list->last();
            if (! $last instanceof DisputeEvent || $last->state !== PaymentDisputeState::Opened || in_array($dispute->id, $answered, true)) {
                continue;
            }
            $first = $list->first(static fn (DisputeEvent $event): bool => $event->state === PaymentDisputeState::Opened);
            $named = $list->filter(static fn (DisputeEvent $event): bool => $event->amount !== null && $event->currency !== null)->last();
            $charge = $charges->get($dispute->charge_id);
            $openedOn = $first instanceof DisputeEvent ? $this->days->dayOf($first->happened_at) : $this->days->dayOf($dispute->created_at);
            if ($openedOn > $query->to) {
                continue;
            }
            $disputedPayment = $charge instanceof Charge ? $paidBy->get($charge->public_id) : null;
            $disputedPayment = $disputedPayment instanceof Payment ? $disputedPayment : null;
            $open[] = [
                'personKey' => $dispute->person_id,
                'paidBy' => $disputedPayment,
                'outside' => false,
                'day' => $openedOn,
                'type' => 'Dispute',
                'payment' => $disputedPayment?->reference,
                'reference' => null,
                'reason' => null,
                'refunded' => null,
                'dispute' => $dispute->company_reference,
                'disputeStatus' => self::status($last),
                'disputed' => $named instanceof DisputeEvent ? new Money((int) $named->amount, (string) $named->currency) : null,
            ];
        }
        usort($open, static fn (array $one, array $other): int => $one['day'] <=> $other['day']);

        return [...$found, ...$open];
    }

    /**
     * A dispute's status in words, from its last event.
     *
     * @param  DisputeEvent  $last  Its last event on file.
     */
    private static function status(DisputeEvent $last): string
    {
        return match ($last->state) {
            PaymentDisputeState::Opened => 'Open',
            PaymentDisputeState::Won => 'Won',
            PaymentDisputeState::Lost => 'Lost',
        };
    }
}
