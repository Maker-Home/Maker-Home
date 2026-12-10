<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\Capabilities\AccountingLine;
use App\Contracts\Capabilities\AccountingParty;
use App\Contracts\Capabilities\AccountingPayoutItem;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\Ledger\LedgerMovementSource;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditVoid;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\ReadIn\OutsideSale;
use App\Models\ReadIn\OutsideSaleRefund;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutItem;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Memberships\MembershipDays;
use App\Services\People\PersonRecordService;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Services\Reports\Money\MoneyReportWords;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Ledger\LedgerMovement;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * The records of money the books are given, and what waits (docs/design.md PAY-15, QBO-3, QBO-8, P6).
 *
 * What waits is worked out from the records at each run, and never kept: a record recorded on or after the
 * first day posted, of a type the export posts, that has no posting at the plugin yet. A payment or refund in
 * cash, by check or by transfer is always posted; one through a payment company only where the plugin posts
 * that company's sales, from the moment its switch was turned on (QBO-8), as are that company's payouts. A sale
 * read in is posted only where the setting says so. A move of credit is posted on its day, one record for each
 * type of move, payer and day.
 *
 * Each record is built as the plain file counts it: its lines are the ledger's movements of it, by the plain
 * file's accounts, taxes among them (PAY-15). Nothing is built from what a plugin keeps.
 */
final readonly class AccountingRecords
{
    /** The prefix of a move of credit's own id. */
    private const string CREDIT_MOVE_PREFIX = 'cm';

    /** The sources of the ledger's movements that are moves of credit. */
    private const array CREDIT_SOURCES = [LedgerMovementSource::CreditSpent, LedgerMovementSource::LineSpent, LedgerMovementSource::LineLeftCredit, LedgerMovementSource::VoidGivenBack, LedgerMovementSource::CreditPayout];

    /**
     * @param  LedgerPeriods  $periods  The ledger's movements by day.
     * @param  AccountingPostings  $postings  The postings already made.
     * @param  PersonRecordService  $people  A person's email.
     * @param  ReimbursementReceipts  $receipts  A reimbursement's receipt pictures.
     * @param  MembershipDays  $days  The organization's day of a moment.
     */
    public function __construct(
        private LedgerPeriods $periods,
        private AccountingPostings $postings,
        private PersonRecordService $people,
        private ReimbursementReceipts $receipts,
        private MembershipDays $days,
    ) {}

    /**
     * The records that wait at a plugin: recorded from a day, of the types the export posts, with no posting
     * there yet, in the order they were recorded within each type, the types in the order a record depends
     * on another: payments, refunds, credit, sales read in, payments to people and their voids, then payouts.
     *
     * @param  int  $pluginKey  The accounting plugin's row key.
     * @param  AccountingScope  $scope  Whose sales it posts.
     * @param  string  $from  The first day posted.
     * @param  bool  $outsideSales  Whether sales read in are posted.
     * @param  int  $limit  The most.
     * @return list<array{type: AccountingRecordType, id: string, day: string}>
     */
    public function waiting(int $pluginKey, AccountingScope $scope, string $from, bool $outsideSales, int $limit): array
    {
        $today = $this->days->today();
        if ($from === '' || $from > $today) {
            return [];
        }
        $companies = $this->companiesOf($scope);
        $found = [];
        $add = function (AccountingRecordType $type, iterable $records) use (&$found, $limit): void {
            foreach ($records as [$id, $day]) {
                if (count($found) >= $limit) {
                    return;
                }
                $found[] = ['type' => $type, 'id' => (string) $id, 'day' => (string) $day];
            }
        };
        $posted = fn (AccountingRecordType $type): Builder => $this->postings->table()->select('record_id')->where('plugin_id', $pluginKey)->where('record_type', $type->value);

        $payments = Payment::query()->where('received_on', '>=', $from)->where('brought_by_import', false)
            ->where(static function (EloquentBuilder $query) use ($companies): void {
                $query->whereIn('method', [LedgerPaymentMethod::Cash->value, LedgerPaymentMethod::Check->value, LedgerPaymentMethod::Transfer->value]);
                foreach ($companies as $publicId => $since) {
                    $query->orWhere(static fn (EloquentBuilder $company): EloquentBuilder => $company->where('method', LedgerPaymentMethod::Plugin->value)->where('plugin', $publicId)->where('created_at', '>=', $since));
                }
            })
            ->whereNotIn('public_id', $posted(AccountingRecordType::Payment))->orderBy('id')->limit($limit);
        $add(AccountingRecordType::Payment, array_map(static fn (Payment $payment): array => [$payment->public_id, $payment->received_on], $payments->get()->all()));

        $refunds = Refund::query()->join('payments', 'payments.id', '=', 'refunds.payment_id')->where('refunds.brought_by_import', false)
            ->where(fn (EloquentBuilder $day): EloquentBuilder => $day->where('refunds.given_back_on', '>=', $from)->orWhere(fn (EloquentBuilder $made): EloquentBuilder => $made->whereNull('refunds.given_back_on')->where('refunds.created_at', '>=', $this->days->momentOf($from))))
            ->where(static function (EloquentBuilder $query) use ($companies): void {
                $query->whereIn('payments.method', [LedgerPaymentMethod::Cash->value, LedgerPaymentMethod::Check->value, LedgerPaymentMethod::Transfer->value]);
                foreach ($companies as $publicId => $since) {
                    $query->orWhere(static fn (EloquentBuilder $company): EloquentBuilder => $company->where('payments.plugin', $publicId)->where('refunds.created_at', '>=', $since));
                }
            })
            ->whereNotIn('refunds.public_id', $posted(AccountingRecordType::Refund))->orderBy('refunds.id')->limit($limit)
            ->get(['refunds.public_id', 'refunds.given_back_on', 'refunds.created_at']);
        $add(AccountingRecordType::Refund, array_map(fn (Refund $refund): array => [$refund->public_id, $refund->given_back_on ?? $this->days->dayOf($refund->created_at)], $refunds->all()));

        $postedMoves = array_flip($posted(AccountingRecordType::CreditMove)->pluck('record_id')->all());
        $moves = [];
        foreach ($this->periods->movements($from, $today) as $movement) {
            if (in_array($movement->source, self::CREDIT_SOURCES, true)) {
                $id = self::creditMoveId($movement);
                if (! isset($postedMoves[$id])) {
                    $moves[$id] = [$id, $movement->day];
                }
            }
        }
        $add(AccountingRecordType::CreditMove, array_values($moves));

        if ($outsideSales) {
            $sales = OutsideSale::query()->where('sold_on', '>=', $from)->whereNotIn('public_id', $posted(AccountingRecordType::OutsideSale))->orderBy('id')->limit($limit)->get();
            $add(AccountingRecordType::OutsideSale, array_map(static fn (OutsideSale $sale): array => [$sale->public_id, $sale->sold_on], $sales->all()));
            $given = OutsideSaleRefund::query()->where('refunded_on', '>=', $from)->whereNotIn('public_id', $posted(AccountingRecordType::OutsideSaleRefund))->orderBy('id')->limit($limit)->get();
            $add(AccountingRecordType::OutsideSaleRefund, array_map(static fn (OutsideSaleRefund $refund): array => [$refund->public_id, (string) $refund->refunded_on], $given->all()));
        }

        $paid = InstructorPayment::query()->where('paid_on', '>=', $from)->whereNotIn('public_id', $posted(AccountingRecordType::InstructorPayment))->orderBy('id')->limit($limit)->get();
        $add(AccountingRecordType::InstructorPayment, array_map(static fn (InstructorPayment $payment): array => [$payment->public_id, $payment->paid_on], $paid->all()));
        $paidVoids = InstructorPaymentVoid::query()->whereIn('instructor_payment_id', InstructorPayment::query()->select('id')->where('paid_on', '>=', $from))
            ->whereNotIn('public_id', $posted(AccountingRecordType::InstructorPaymentVoid))->orderBy('id')->limit($limit)->get();
        $add(AccountingRecordType::InstructorPaymentVoid, array_map(fn (InstructorPaymentVoid $void): array => [$void->public_id, $this->days->dayOf($void->created_at)], $paidVoids->all()));

        $credited = Credit::query()->where('source_record', 'like', 'reimbursementRequest:%')->where('created_at', '>=', $from)
            ->whereNotIn('public_id', $posted(AccountingRecordType::ReimbursementCredit))->orderBy('id')->limit($limit)->get();
        $add(AccountingRecordType::ReimbursementCredit, array_map(fn (Credit $credit): array => [$credit->public_id, $this->days->dayOf($credit->created_at)], $credited->all()));
        $creditVoids = CreditVoid::query()->whereIn('credit_id', Credit::query()->select('id')->where('source_record', 'like', 'reimbursementRequest:%')->where('created_at', '>=', $from))
            ->whereNotIn('public_id', $posted(AccountingRecordType::ReimbursementCreditVoid))->orderBy('id')->limit($limit)->get();
        $add(AccountingRecordType::ReimbursementCreditVoid, array_map(fn (CreditVoid $void): array => [$void->public_id, $this->days->dayOf($void->created_at)], $creditVoids->all()));

        foreach ($companies as $publicId => $since) {
            $plugin = PluginRecord::query()->where('public_id', $publicId)->value('id');
            if ($plugin === null) {
                continue;
            }
            $payouts = Payout::query()->where('plugin_id', (int) $plugin)->where('paid_out_at', '>=', $since)
                ->whereNotIn('public_id', $posted(AccountingRecordType::Payout))->orderBy('paid_out_at')->orderBy('id')->limit($limit)->get();
            $add(AccountingRecordType::Payout, array_map(fn (Payout $payout): array => [$payout->public_id, $this->days->dayOf($payout->paid_out_at)], $payouts->all()));
        }

        return $found;
    }

    /**
     * A record as the books are given it; a refusal where it cannot be given yet, and null where it is gone.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     * @param  int  $pluginKey  The accounting plugin's row key, whose postings a void and a payout read.
     * @return AccountingRecord|Refusal|null A refusal with code `needsPerson` for a payout that holds a sale this
     *                                       system did not make, or that does not add up; `unavailable` for a payout
     *                                       one of whose items is not posted yet, a void whose record is not posted
     *                                       yet, or a receipt that cannot be read now.
     */
    public function build(AccountingPostingRow $posting, int $pluginKey): AccountingRecord|Refusal|null
    {
        return match ($posting->recordType) {
            AccountingRecordType::Payment => $this->payment($posting),
            AccountingRecordType::Refund => $this->refund($posting),
            AccountingRecordType::CreditMove => $this->creditMove($posting),
            AccountingRecordType::OutsideSale => $this->outsideSale($posting),
            AccountingRecordType::OutsideSaleRefund => $this->outsideSaleRefund($posting),
            AccountingRecordType::InstructorPayment => $this->instructorPayment($posting),
            AccountingRecordType::InstructorPaymentVoid => $this->instructorPaymentVoid($posting, $pluginKey),
            AccountingRecordType::ReimbursementCredit => $this->reimbursementCredit($posting),
            AccountingRecordType::ReimbursementCreditVoid => $this->reimbursementCreditVoid($posting, $pluginKey),
            AccountingRecordType::Payout => $this->payout($posting, $pluginKey),
        };
    }

    /**
     * The facts a posting keeps of a waiting record: its currency, what it moved, the person it is of and the
     * payment plugin its money went through.
     *
     * @param  AccountingRecordType  $type  What it is.
     * @param  string  $id  Its id.
     * @param  string  $day  Its day.
     * @return array{currency: string, amount: int, person: ?int, paymentPlugin: ?string}|null Null where it is gone.
     */
    public function facts(AccountingRecordType $type, string $id, string $day): ?array
    {
        return match ($type) {
            AccountingRecordType::Payment => ($payment = Payment::query()->where('public_id', $id)->first()) === null ? null
                : ['currency' => $payment->currency, 'amount' => $payment->amount, 'person' => $payment->payer_person_id, 'paymentPlugin' => self::pluginName($payment->plugin)],
            AccountingRecordType::Refund => ($refund = Refund::query()->where('public_id', $id)->first()) === null || ($paid = Payment::query()->find($refund->payment_id)) === null ? null
                : ['currency' => $paid->currency, 'amount' => $this->lineTotal($this->movementsOf($refund->given_back_on ?? $this->days->dayOf($refund->created_at), static fn (LedgerMovement $movement): bool => $movement->source === LedgerMovementSource::Refund && $movement->refundKey === $refund->id), true), 'person' => $paid->payer_person_id, 'paymentPlugin' => self::pluginName($paid->plugin)],
            AccountingRecordType::CreditMove => ($moved = $this->movementsOf($day, static fn (LedgerMovement $movement): bool => self::creditMoveId($movement) === $id)) === [] ? null
                : ['currency' => $moved[0]->currency, 'amount' => abs($this->lineTotal($moved, false)), 'person' => $moved[0]->payerKey, 'paymentPlugin' => null],
            AccountingRecordType::OutsideSale => ($sale = OutsideSale::query()->where('public_id', $id)->first()) === null ? null
                : ['currency' => $sale->currency, 'amount' => $sale->amount, 'person' => $sale->person_id, 'paymentPlugin' => PluginRecord::query()->whereKey($sale->plugin_id)->value('name')],
            AccountingRecordType::OutsideSaleRefund => ($given = OutsideSaleRefund::query()->where('public_id', $id)->first()) === null || ($sold = OutsideSale::query()->find($given->outside_sale_id)) === null ? null
                : ['currency' => $sold->currency, 'amount' => $given->amount, 'person' => $sold->person_id, 'paymentPlugin' => PluginRecord::query()->whereKey($sold->plugin_id)->value('name')],
            AccountingRecordType::InstructorPayment => ($payment = InstructorPayment::query()->where('public_id', $id)->first()) === null ? null
                : ['currency' => $this->earningsOf($payment)[0]->currency ?? '', 'amount' => array_sum(array_map(static fn (InstructorEarning $earning): int => $earning->amount, $this->earningsOf($payment))), 'person' => $payment->person_id, 'paymentPlugin' => null],
            AccountingRecordType::InstructorPaymentVoid => ($void = InstructorPaymentVoid::query()->where('public_id', $id)->first()) === null || ($payment = InstructorPayment::query()->find($void->instructor_payment_id)) === null ? null
                : ['currency' => $this->earningsOf($payment)[0]->currency ?? '', 'amount' => array_sum(array_map(static fn (InstructorEarning $earning): int => $earning->amount, $this->earningsOf($payment))), 'person' => $payment->person_id, 'paymentPlugin' => null],
            AccountingRecordType::ReimbursementCredit => ($credit = Credit::query()->where('public_id', $id)->first()) === null ? null
                : ['currency' => $credit->currency, 'amount' => $credit->amount, 'person' => $credit->payer_person_id, 'paymentPlugin' => null],
            AccountingRecordType::ReimbursementCreditVoid => ($void = CreditVoid::query()->where('public_id', $id)->first()) === null || ($credit = Credit::query()->find($void->credit_id)) === null ? null
                : ['currency' => $credit->currency, 'amount' => $credit->amount, 'person' => $credit->payer_person_id, 'paymentPlugin' => null],
            AccountingRecordType::Payout => ($payout = Payout::query()->where('public_id', $id)->first()) === null ? null
                : ['currency' => $payout->currency, 'amount' => $payout->net, 'person' => null, 'paymentPlugin' => PluginRecord::query()->whereKey($payout->plugin_id)->value('name')],
        };
    }

    /**
     * The id of a move of credit: its type, its day, its payer and, for a payout of credit, the payout.
     *
     * @param  LedgerMovement  $movement  One of its movements.
     */
    public static function creditMoveId(LedgerMovement $movement): string
    {
        return self::CREDIT_MOVE_PREFIX.substr(hash('sha256', implode('|', [$movement->source->value, $movement->day, $movement->payerKey ?? '', $movement->source === LedgerMovementSource::CreditPayout ? ($movement->payoutKey ?? '') : ''])), 0, 30);
    }

    /**
     * The payment companies whose sales the plugin posts, by their plugins' public ids, each with the moment from which.
     *
     * @param  AccountingScope  $scope  The scope.
     * @return array<string, \DateTimeImmutable>
     */
    private function companiesOf(AccountingScope $scope): array
    {
        $companies = [];
        foreach ($scope->postsSalesFrom as $name => $since) {
            $publicId = PluginRecord::query()->where('name', $name)->value('public_id');
            if ($publicId !== null) {
                $companies[(string) $publicId] = $since;
            }
        }

        return $companies;
    }

    /**
     * A payment.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function payment(AccountingPostingRow $posting): ?AccountingRecord
    {
        $payment = Payment::query()->where('public_id', $posting->recordId)->first();
        if ($payment === null) {
            return null;
        }
        $lines = $this->linesOf($this->movementsOf($payment->received_on, static fn (LedgerMovement $movement): bool => $movement->source === LedgerMovementSource::Payment && $movement->paymentKey === $payment->id), false);
        $company = $payment->method === LedgerPaymentMethod::Plugin ? Charge::query()->where('public_id', $payment->reference)->value('company_reference') : null;

        return new AccountingRecord(
            AccountingRecordType::Payment,
            'payment:'.$payment->public_id,
            $posting->publicId,
            $payment->received_on,
            $payment->currency,
            $lines,
            'Payment '.$payment->public_id,
            $payment->method === LedgerPaymentMethod::Plugin ? null : $payment->method->value,
            self::pluginName($payment->plugin),
            $company === null ? null : (string) $company,
            $payment->method === LedgerPaymentMethod::Plugin ? null : $payment->note,
            $this->party($payment->payer_person_id, $posting->pluginKey),
        );
    }

    /**
     * A refund.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function refund(AccountingPostingRow $posting): ?AccountingRecord
    {
        $refund = Refund::query()->where('public_id', $posting->recordId)->first();
        $payment = $refund === null ? null : Payment::query()->find($refund->payment_id);
        if ($refund === null || $payment === null) {
            return null;
        }
        $day = $refund->given_back_on ?? $this->days->dayOf($refund->created_at);
        $lines = $this->linesOf($this->movementsOf($day, static fn (LedgerMovement $movement): bool => $movement->source === LedgerMovementSource::Refund && $movement->refundKey === $refund->id), true);
        $company = RefundOrder::query()->where('public_id', $refund->reference)->value('company_reference');
        if ($company === null && str_starts_with($refund->reference, 'company:')) {
            $company = substr($refund->reference, strrpos($refund->reference, ':') + 1);
        }

        return new AccountingRecord(
            AccountingRecordType::Refund,
            'refund:'.$refund->public_id,
            $posting->publicId,
            $day,
            $payment->currency,
            $lines,
            'Refund '.$refund->public_id.' of payment '.$payment->public_id.': '.$refund->reason,
            $payment->method === LedgerPaymentMethod::Plugin ? null : $payment->method->value,
            self::pluginName($payment->plugin),
            $company === null ? null : (string) $company,
            null,
            $this->party($payment->payer_person_id, $posting->pluginKey),
        );
    }

    /**
     * A move of credit: one type of move, of one payer, on one day. A payout of credit carries the way it was paid out.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function creditMove(AccountingPostingRow $posting): ?AccountingRecord
    {
        $moved = $this->movementsOf($posting->day, static fn (LedgerMovement $movement): bool => self::creditMoveId($movement) === $posting->recordId);
        if ($moved === []) {
            return null;
        }
        $method = null;
        if ($moved[0]->source === LedgerMovementSource::CreditPayout && $moved[0]->payoutKey !== null) {
            $orderKey = CreditPayout::query()->whereKey($moved[0]->payoutKey)->value('credit_payout_order_id');
            $order = $orderKey === null ? null : CreditPayoutOrder::query()->whereKey((int) $orderKey)->first();
            $method = $order?->method->value;
        }

        return new AccountingRecord(
            AccountingRecordType::CreditMove,
            'creditMove:'.$posting->recordId,
            $posting->publicId,
            $posting->day,
            $moved[0]->currency,
            $this->linesOf($moved, false),
            'Credit: '.$moved[0]->source->value,
            $method,
            party: $moved[0]->payerKey === null ? null : $this->party($moved[0]->payerKey, $posting->pluginKey),
        );
    }

    /**
     * A sale read in.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function outsideSale(AccountingPostingRow $posting): ?AccountingRecord
    {
        $sale = OutsideSale::query()->where('public_id', $posting->recordId)->first();
        if ($sale === null) {
            return null;
        }

        return new AccountingRecord(
            AccountingRecordType::OutsideSale,
            'outsideSale:'.$sale->public_id,
            $posting->publicId,
            $sale->sold_on,
            $sale->currency,
            $this->linesOf($this->movementsOf($sale->sold_on, static fn (LedgerMovement $movement): bool => $movement->source === LedgerMovementSource::OutsideSale && $movement->outsideSaleKey === $sale->id), false),
            'Sale '.$sale->company_reference.($sale->place === null ? '' : ' at '.$sale->place),
            null,
            PluginRecord::query()->whereKey($sale->plugin_id)->value('name'),
            $sale->company_reference,
            null,
            $sale->person_id === null ? null : $this->party($sale->person_id, $posting->pluginKey),
        );
    }

    /**
     * What was given back of a sale read in.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function outsideSaleRefund(AccountingPostingRow $posting): ?AccountingRecord
    {
        $given = OutsideSaleRefund::query()->where('public_id', $posting->recordId)->first();
        $sale = $given === null ? null : OutsideSale::query()->find($given->outside_sale_id);
        if ($given === null || $sale === null) {
            return null;
        }
        $day = (string) $given->refunded_on;

        return new AccountingRecord(
            AccountingRecordType::OutsideSaleRefund,
            'outsideSaleRefund:'.$given->public_id,
            $posting->publicId,
            $day,
            $sale->currency,
            $this->linesOf($this->movementsOf($day, static fn (LedgerMovement $movement): bool => $movement->source === LedgerMovementSource::OutsideSaleRefund && $movement->outsideSaleRefundKey === $given->id), true),
            'Refund of sale '.$sale->company_reference,
            null,
            PluginRecord::query()->whereKey($sale->plugin_id)->value('name'),
            $sale->company_reference,
            null,
            $sale->person_id === null ? null : $this->party($sale->person_id, $posting->pluginKey),
        );
    }

    /**
     * A payment to a person (INS-6): its pay in one line, and each reimbursement in a line of its own on the
     * expense account its approval named, with the receipt pictures.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function instructorPayment(AccountingPostingRow $posting): AccountingRecord|Refusal|null
    {
        $payment = InstructorPayment::query()->where('public_id', $posting->recordId)->first();
        if ($payment === null) {
            return null;
        }
        $earnings = $this->earningsOf($payment);
        $pay = 0;
        $lines = [];
        $receipts = [];
        foreach ($earnings as $earning) {
            if ($earning->type !== InstructorEarningType::Reimbursement) {
                $pay += $earning->amount;

                continue;
            }
            $request = ReimbursementRequest::query()->where('earning_id', $earning->id)->first();
            $lines[] = new AccountingLine(AccountingLine::REIMBURSEMENT, $earning->amount, $request === null ? 'Reimbursement' : $request->description, null, self::expenseAccount($request));
            if ($request !== null) {
                $read = $this->receipts->contentsOf($request);
                if ($read instanceof Refusal) {
                    return $read;
                }
                $receipts = [...$receipts, ...$read];
            }
        }
        if ($pay !== 0) {
            array_unshift($lines, new AccountingLine(AccountingLine::PAY, $pay, 'Pay'));
        }

        return new AccountingRecord(
            AccountingRecordType::InstructorPayment,
            'instructorPayment:'.$payment->public_id,
            $posting->publicId,
            $payment->paid_on,
            $earnings[0]->currency ?? $posting->currency,
            $lines,
            'Payment '.$payment->public_id.($payment->note === null ? '' : ': '.$payment->note),
            $payment->method->value,
            null,
            null,
            $payment->reference,
            $this->party($payment->person_id, $posting->pluginKey),
            receipts: $receipts,
        );
    }

    /**
     * The void of a payment to a person: it takes back what the payment's posting made, once that is posted.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     * @param  int  $pluginKey  The plugin's row key.
     */
    private function instructorPaymentVoid(AccountingPostingRow $posting, int $pluginKey): AccountingRecord|Refusal|null
    {
        $void = InstructorPaymentVoid::query()->where('public_id', $posting->recordId)->first();
        $payment = $void === null ? null : InstructorPayment::query()->find($void->instructor_payment_id);
        if ($void === null || $payment === null) {
            return null;
        }

        return $this->voidOf(AccountingRecordType::InstructorPaymentVoid, 'instructorPaymentVoid:'.$void->public_id, $posting, $pluginKey, AccountingRecordType::InstructorPayment, $payment->public_id, $payment->person_id, 'Void of payment '.$payment->public_id.': '.$void->reason);
    }

    /**
     * A reimbursement given as credit: an expense against the liability for members' credit, with its receipt pictures.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     */
    private function reimbursementCredit(AccountingPostingRow $posting): AccountingRecord|Refusal|null
    {
        $credit = Credit::query()->where('public_id', $posting->recordId)->first();
        if ($credit === null) {
            return null;
        }
        $request = ReimbursementRequest::query()->where('credit_id', $credit->id)->first();
        $receipts = $request === null ? [] : $this->receipts->contentsOf($request);
        if ($receipts instanceof Refusal) {
            return $receipts;
        }

        return new AccountingRecord(
            AccountingRecordType::ReimbursementCredit,
            'reimbursementCredit:'.$credit->public_id,
            $posting->publicId,
            $this->days->dayOf($credit->created_at),
            $credit->currency,
            [new AccountingLine(AccountingLine::REIMBURSEMENT, $credit->amount, $request === null ? $credit->reason : $request->description, null, self::expenseAccount($request))],
            $credit->reason,
            party: $this->party($credit->payer_person_id, $posting->pluginKey),
            receipts: $receipts,
        );
    }

    /**
     * The void of a reimbursement given as credit.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     * @param  int  $pluginKey  The plugin's row key.
     */
    private function reimbursementCreditVoid(AccountingPostingRow $posting, int $pluginKey): AccountingRecord|Refusal|null
    {
        $void = CreditVoid::query()->where('public_id', $posting->recordId)->first();
        $credit = $void === null ? null : Credit::query()->find($void->credit_id);
        if ($void === null || $credit === null) {
            return null;
        }

        return $this->voidOf(AccountingRecordType::ReimbursementCreditVoid, 'reimbursementCreditVoid:'.$void->public_id, $posting, $pluginKey, AccountingRecordType::ReimbursementCredit, $credit->public_id, $credit->payer_person_id, 'Void of credit '.$credit->public_id.': '.$void->reason);
    }

    /**
     * A void, once its record's posting is posted: it names the object to take back. A record whose object was
     * deleted there leaves nothing to take back, and the void names none.
     *
     * @param  AccountingRecordType  $type  The void's type.
     * @param  string  $reference  The void's reference.
     * @param  AccountingPostingRow  $posting  The void's posting.
     * @param  int  $pluginKey  The plugin's row key.
     * @param  AccountingRecordType  $voidedType  The type of what it voids.
     * @param  string  $voidedId  The id of what it voids.
     * @param  int  $personKey  Who it is of.
     * @param  string  $words  What it is.
     * @return AccountingRecord|Refusal A refusal with code `unavailable` while what it voids is not posted.
     */
    private function voidOf(AccountingRecordType $type, string $reference, AccountingPostingRow $posting, int $pluginKey, AccountingRecordType $voidedType, string $voidedId, int $personKey, string $words): AccountingRecord|Refusal
    {
        $voided = $this->postings->forRecord($pluginKey, $voidedType, $voidedId);
        if ($voided === null || ($voided->state !== AccountingPostingState::Posted && $voided->state !== AccountingPostingState::DeletedThere)) {
            return new Refusal(RefusalCode::Unavailable, 'It waits for what it voids to be posted.', 'A void is posted after its record.');
        }
        $object = $voided->state === AccountingPostingState::Posted && $voided->externalType !== null && $voided->externalId !== null ? new AccountingVoided($voided->externalType, $voided->externalId) : null;

        return new AccountingRecord($type, $reference, $posting->publicId, $posting->day, $voided->currency, [], $words, party: $this->party($personKey, $posting->pluginKey), voids: $object);
    }

    /**
     * A payout of a company whose sales are posted (QBO-8): its items, each payment and refund with the books'
     * id of its own posting. A payout one of whose items is a payment or refund not posted yet, or not this
     * system's, waits for a person: nothing is posted for a sale this system did not make.
     *
     * @param  AccountingPostingRow  $posting  Its posting.
     * @param  int  $pluginKey  The plugin's row key.
     */
    private function payout(AccountingPostingRow $posting, int $pluginKey): AccountingRecord|Refusal|null
    {
        $payout = Payout::query()->where('public_id', $posting->recordId)->first();
        if ($payout === null) {
            return null;
        }
        $company = PluginRecord::query()->find($payout->plugin_id);
        $items = [];
        $waiting = [];
        $foreign = [];
        $sum = 0;
        foreach (PayoutItem::query()->where('payout_id', $payout->id)->orderBy('position')->get() as $item) {
            if ($item->amount === null || $item->fee === null) {
                return new Refusal(RefusalCode::NeedsPerson, 'The payment company reported this payout without its items, so it is not posted. Post it by hand.', 'The payout\'s plugin reads no items (INT-18).');
            }
            $posted = null;
            if ($item->type === PaymentSettlementItemType::Payment || $item->type === PaymentSettlementItemType::Refund) {
                $own = $item->type === PaymentSettlementItemType::Payment ? $this->paymentOfCharge((string) $company?->public_id, $item->company_reference) : $this->refundOfCompany((string) $company?->public_id, $item->company_reference);
                $found = $own === null ? null : $this->postings->forRecord($pluginKey, $item->type === PaymentSettlementItemType::Payment ? AccountingRecordType::Payment : AccountingRecordType::Refund, $own);
                if ($own === null) {
                    $foreign[] = $item->type->value.' '.$item->company_reference;
                } elseif ($found === null || $found->state !== AccountingPostingState::Posted) {
                    $waiting[] = $item->type->value.' '.$item->company_reference;
                } else {
                    $posted = $found->externalId;
                }
            }
            $sum += $item->amount - $item->fee;
            $items[] = new AccountingPayoutItem($item->type, $item->company_reference, $item->amount, $item->fee, $posted);
        }
        if ($items === [] || $sum !== $payout->net) {
            return new Refusal(RefusalCode::NeedsPerson, 'This payout\'s items do not add up to what it paid out, so it is not posted. Post it by hand.', 'The items\' nets do not add up to the payout\'s net (QBO-8).');
        }
        if ($foreign !== []) {
            return new Refusal(RefusalCode::NeedsPerson, 'This payout holds what this system did not make, so it is not posted. Post it by hand: '.implode('; ', array_slice($foreign, 0, 5)).(count($foreign) > 5 ? '; and '.(count($foreign) - 5).' more' : '').'.', 'Nothing is posted for a sale this system did not make (QBO-8).');
        }
        if ($waiting !== []) {
            return new Refusal(RefusalCode::Unavailable, 'This payout waits for its items to be posted: '.implode('; ', array_slice($waiting, 0, 5)).(count($waiting) > 5 ? '; and '.(count($waiting) - 5).' more' : '').'.', 'A payout is posted once every payment and refund in it is posted; it is tried again.');
        }

        return new AccountingRecord(
            AccountingRecordType::Payout,
            'payout:'.$payout->public_id,
            $posting->publicId,
            $this->days->dayOf($payout->paid_out_at),
            $payout->currency,
            [],
            'Payout '.$payout->company_reference,
            null,
            $company?->name,
            $payout->company_reference,
            payoutItems: $items,
            payoutNet: $payout->net,
        );
    }

    /**
     * The public id of the payment here a payment company's charge paid; null where none.
     *
     * @param  string  $pluginPublicId  The payment plugin's public id.
     * @param  string  $companyReference  The company's id for the charge.
     */
    private function paymentOfCharge(string $pluginPublicId, string $companyReference): ?string
    {
        $charge = Charge::query()->where('company_reference', $companyReference)->value('public_id');
        $id = $charge === null ? null : Payment::query()->where('plugin', $pluginPublicId)->where('reference', (string) $charge)->value('public_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The public id of the refund here a payment company's refund is; null where none.
     *
     * @param  string  $pluginPublicId  The payment plugin's public id.
     * @param  string  $companyReference  The company's id for the refund.
     */
    private function refundOfCompany(string $pluginPublicId, string $companyReference): ?string
    {
        $order = RefundOrder::query()->where('company_reference', $companyReference)->value('public_id');
        $id = Refund::query()->whereIn('reference', array_values(array_filter([$order === null ? null : (string) $order, 'company:'.$pluginPublicId.':'.$companyReference])))->value('public_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The ledger's movements of one day that a test keeps.
     *
     * @param  string  $day  The day.
     * @param  \Closure(LedgerMovement): bool  $keep  Which.
     * @return list<LedgerMovement>
     */
    private function movementsOf(string $day, \Closure $keep): array
    {
        return array_values(array_filter($this->periods->movements($day, $day), $keep));
    }

    /**
     * Movements as lines, by the plain file's accounts, one line for each account and words, in their order.
     *
     * @param  list<LedgerMovement>  $movements  The movements.
     * @param  bool  $givenBack  Whether the lines are what was given back, rather than what was received less what was given back.
     * @return list<AccountingLine>
     */
    private function linesOf(array $movements, bool $givenBack): array
    {
        $lines = [];
        foreach ($movements as $movement) {
            $amount = $givenBack ? $movement->givenBack : $movement->net()->amount;
            if ($amount === 0) {
                continue;
            }
            $account = MoneyReportWords::account($movement);
            $key = $account."\n".$movement->words;
            $lines[$key] = new AccountingLine($account, ($lines[$key]->amount ?? 0) + $amount, $movement->words, $movement->taxName);
        }

        return array_values($lines);
    }

    /**
     * What some movements came to.
     *
     * @param  list<LedgerMovement>  $movements  The movements.
     * @param  bool  $givenBack  Whether to count what was given back.
     */
    private function lineTotal(array $movements, bool $givenBack): int
    {
        return array_sum(array_map(static fn (AccountingLine $line): int => $line->amount, $this->linesOf($movements, $givenBack)));
    }

    /**
     * The lines of earnings a payment to a person paid.
     *
     * @param  InstructorPayment  $payment  The payment.
     * @return list<InstructorEarning>
     */
    private function earningsOf(InstructorPayment $payment): array
    {
        $keys = InstructorPaymentLine::query()->where('instructor_payment_id', $payment->id)->orderBy('id')->pluck('instructor_earning_id')->all();

        return array_values(InstructorEarning::query()->whereIn('id', $keys)->orderBy('id')->get()->all());
    }

    /**
     * Who a record is of; null where the person is gone. The ids the books already gave them, which are the
     * company's, are added by the export for the company it posts to ({@see AccountingExport::post()}).
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $pluginKey  The plugin's row key.
     */
    private function party(int $personKey, int $pluginKey): ?AccountingParty
    {
        $person = Person::query()->find($personKey);

        return $person === null ? null : new AccountingParty($person->public_id, $person->legal_name, $this->people->email($person)?->value);
    }

    /**
     * The expense account a reimbursement's approval named; null where none.
     *
     * @param  ?ReimbursementRequest  $request  The request.
     */
    private static function expenseAccount(?ReimbursementRequest $request): ?SettingChoice
    {
        return $request?->expense_account_reference === null ? null : SettingChoice::fromKept(['id' => $request->expense_account_reference, 'name' => (string) $request->expense_account_name]);
    }

    /**
     * A payment plugin's name by its public id; null for none.
     *
     * @param  ?string  $publicId  The plugin's public id.
     */
    private static function pluginName(?string $publicId): ?string
    {
        if ($publicId === null) {
            return null;
        }
        $name = PluginRecord::query()->where('public_id', $publicId)->value('name');

        return $name === null ? null : (string) $name;
    }
}
