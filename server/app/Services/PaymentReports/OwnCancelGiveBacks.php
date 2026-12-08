<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\GiveBackRefused;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The one rule of what a person's own cancel gives back (docs/design.md EVT-7, MEM-24, PAY-10): of each source
 * that paid some lines, the share the caller works out of what it has left of them. Each payment's share is ordered
 * back to the method that paid and confirmed by the person who cancels, in a savepoint of its own, an order whose
 * money becomes credit where it fails later. Where the refunds part refuses it because the money cannot go back
 * there ({@see CREDITED_REFUSALS}: a payment made outside, a plugin that is gone or off, a company that gives back
 * only the whole), the savepoint is undone and that payment's share of each line becomes credit the person who paid
 * can spend at once ({@see Ledger::creditBack()}); so does the share of what a credit spent paid. A plugin that
 * refused for a moment, installed and not off, refuses the cancel as `unavailable`, so the person tries again and the
 * money goes back to the method. A dispute, and every other refusal, refuses the cancel: the dispute decides
 * (PAY-11). The credit is the system's. Every payer of the lines is locked first, ledger locks and then rows in the
 * order of their keys, so what each source has left is read where nothing else gives the same money back.
 *
 * A registration's own cancel and change of option and a membership's cancel while its first term waits each give
 * back through it, inside their own transaction.
 */
final readonly class OwnCancelGiveBacks
{
    /** The refusals of a refund that mean the money cannot go back to the method, so it becomes credit. */
    public const array CREDITED_REFUSALS = [RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::PartRefundNotOffered];

    /** The most characters a refund's reason and a credit's words keep. */
    private const int MOST_CHARACTERS = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The savepoint of each refund. Its default connection is asked at each call.
     * @param  Ledger  $ledger  The payers' locks, and the credit given back.
     * @param  RefundOrders  $refunds  What each payment has left of the lines, and the refunds' orders.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Ledger $ledger,
        private RefundOrders $refunds,
        private LoggerInterface $log,
    ) {}

    /**
     * Give back the share of a person's own cancel, inside the caller's transaction.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  \Closure(array<int, int>, string): array<int, int>  $share  What goes back of each line from one source, given what the source has left of each line by the line's row key and its currency, by the line's position in the lines.
     * @param  ActedBy  $by  Who cancels: each refund is ordered and confirmed in their name.
     * @param  string  $reason  Why, for the payer.
     * @param  string  $creditWords  What a credit given back says first.
     * @param  string  $refundWords  What a refund says first.
     * @param  string  $about  The public id of what is canceled, for the log.
     * @return array{first: ?RefundOrder, refunded: int, credited: int} The first refund ordered, null where none is; and what went back to the methods and what became credit, in minor units.
     *
     * @throws GiveBackRefused Where the refunds part refuses for any other reason, a payment is disputed, a plugin that can still be asked could not be reached, or a payer was merged meanwhile, answered as not found, so nothing of the cancel is written.
     */
    public function giveBack(array $lines, \Closure $share, ActedBy $by, string $reason, string $creditWords, string $refundWords, string $about): array
    {
        $answer = ['first' => null, 'refunded' => 0, 'credited' => 0];
        if ($lines === []) {
            return $answer;
        }

        try {
            $this->ledger->lockPayersOf($lines);
        } catch (PayerNoLongerStands) {
            throw new GiveBackRefused(StandardRefusals::notFound());
        }
        $lineKeys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        $allocations = PaymentAllocation::query()->whereIn('invoice_line_id', $lineKeys)->orderBy('id')->get();
        $payments = array_values(Payment::query()->whereKey(array_values(array_unique(array_filter($allocations->pluck('payment_id')->all()))))->orderBy('id')->get()->all());
        $left = $this->refunds->leftOfEach($payments);
        foreach ($payments as $payment) {
            $back = [];
            $total = 0;
            foreach ($share($left[$payment->id] ?? [], $payment->currency) as $lineKey => $amount) {
                $back[] = ['line' => $lines[$lineKey], 'amount' => $amount];
                $total += $amount;
            }
            if ($total <= 0) {
                continue;
            }
            $named = array_map(static fn (array $part): array => ['lineId' => $part['line']->public_id, 'amount' => $part['amount']], $back);
            try {
                $order = $this->connections->connection()->transaction(fn (): RefundOrder => $this->orderAndConfirm($payment, new Money($total, $payment->currency), $named, $by, mb_substr($refundWords.': '.$reason, 0, self::MOST_CHARACTERS), $about));
                $answer['first'] ??= $order;
                $answer['refunded'] += $total;
            } catch (GiveBackRefused $refused) {
                if (! in_array($refused->refusal->code, self::CREDITED_REFUSALS, true) || $this->refunds->isDisputed($payment)) {
                    throw $refused;
                }
                if ($refused->refusal->code === RefusalCode::PluginNotOffered && ! $this->refunds->pluginIsGone($payment)) {
                    // The plugin refused for a moment, and the money can still go back to the method that paid.
                    throw new GiveBackRefused(new Refusal(RefusalCode::Unavailable, 'The payment company can\'t be reached right now, so this can\'t be canceled yet. Try again in a few minutes.', 'The plugin that took the payment is installed and not off, but could not be asked now; the money can still go back to it, so no credit is given.'));
                }
                foreach ($back as $part) {
                    $this->creditBack($part['line'], $part['amount'], $payment, $creditWords, $about);
                    $answer['credited'] += $part['amount'];
                }
            }
        }
        // Credit spent on the lines, by whose credit it was, less what was given back of it as credit before.
        $spent = [];
        $newest = [];
        $creditPayers = Credit::query()->whereKey(array_values(array_unique(array_filter($allocations->pluck('credit_id')->all()))))->pluck('payer_person_id', 'id')->all();
        foreach ($allocations as $allocation) {
            if ($allocation->credit_id === null || $allocation->payment_id !== null) {
                continue;
            }
            $payerKey = (int) ($creditPayers[$allocation->credit_id] ?? 0);
            $spent[$payerKey][$allocation->invoice_line_id] = ($spent[$payerKey][$allocation->invoice_line_id] ?? 0) + $allocation->amount;
            $newest[$payerKey] = max($newest[$payerKey] ?? 0, (int) $allocation->credit_id);
        }
        if ($spent !== []) {
            foreach (Credit::query()->whereIn('given_back_of_line_id', $lineKeys)->whereNull('from_payment_id')->whereNull('from_line_id')->whereIn('payer_person_id', array_keys($spent))->get() as $given) {
                $spent[$given->payer_person_id][(int) $given->given_back_of_line_id] = ($spent[$given->payer_person_id][(int) $given->given_back_of_line_id] ?? 0) - $given->amount;
            }
        }
        foreach ($spent as $payerKey => $ofLines) {
            $credit = Credit::query()->whereKey($newest[$payerKey])->firstOrFail();
            foreach ($share($ofLines, $credit->currency) as $lineKey => $amount) {
                $this->creditBack($lines[$lineKey], $amount, $credit, $creditWords, $about);
                $answer['credited'] += $amount;
            }
        }

        return $answer;
    }

    /**
     * Give back what one source paid of a line as credit to spend, the system's own act.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  How much, in minor units.
     * @param  Payment|Credit  $from  The payment that paid it, or a credit spent on it.
     * @param  string  $words  What the credit says first, for the payer.
     * @param  string  $about  The public id of what is canceled, for the log.
     *
     * @throws GiveBackRefused Where the ledger refuses, so nothing of the cancel is written.
     */
    private function creditBack(InvoiceLine $line, int $amount, Payment|Credit $from, string $words, string $about): void
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
        $credited = $this->ledger->creditBack($invoice, $line, $amount, $from, mb_substr("{$words}: {$line->words}", 0, self::MOST_CHARACTERS), ActedBy::system());
        if ($credited instanceof Refusal) {
            throw new GiveBackRefused($credited);
        }
        $this->log->info('What a cancel gave back is held as credit', ['canceled' => $about, 'invoiceLineId' => $line->public_id, 'amount' => $amount]);
    }

    /**
     * Order a refund of what goes back of some lines, and confirm it, an order whose money becomes credit where it fails later.
     *
     * @param  Payment  $payment  The payment that paid them.
     * @param  Money  $total  What goes back in all.
     * @param  list<array{lineId: string, amount: int}>  $back  What goes back of each line.
     * @param  ActedBy  $orderer  Who orders and confirms it.
     * @param  string  $reason  Why, for the payer.
     * @param  string  $about  The public id of what is canceled, for the log.
     *
     * @throws GiveBackRefused Where the refunds part refuses the order or its confirmation.
     */
    private function orderAndConfirm(Payment $payment, Money $total, array $back, ActedBy $orderer, string $reason, string $about): RefundOrder
    {
        $order = $this->refunds->order($payment, $total, $back, $reason, $orderer, creditOnFailure: true);
        if ($order instanceof Refusal) {
            throw new GiveBackRefused($order);
        }
        $confirmed = $this->refunds->confirm($order, $orderer);
        if ($confirmed instanceof Refusal) {
            throw new GiveBackRefused($confirmed);
        }
        $this->log->info('Refund ordered for a cancel', ['canceled' => $about, 'refundOrderId' => $confirmed->public_id]);

        return $confirmed;
    }
}
