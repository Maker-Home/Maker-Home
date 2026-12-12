<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\PaymentActivity;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use App\Support\Ledger\LedgerReferences;

/**
 * The payment lines of a person's activity (docs/design.md ADM-2, R525, PAY-5, PAY-10, P6): a line for
 * each payment the person made, the payments of their list ({@see LedgerReader::paymentsOfPayer()}), at the
 * moment it was recorded, and a line for each refund of one of them, at the moment the refund was made.
 * Lines at one moment come by their record's id, the greater first, compared byte by byte. A payment's
 * line names it by its reference, its amount, its method and the day it was received; a refund's names
 * what it gave back, worked out as the payment's answer works out what was refunded, and the payment.
 * Neither names a note or a reason. The page is read in a fixed number of statements, whatever the limit.
 *
 * The ledger gives a payer's records only to a caller who sees both the payer's name and money
 * ({@see PayerVisibility}), as the person's list of payments does: for any other caller it gives no line.
 */
final readonly class PaymentActivitySource implements ActivitySource
{
    /**
     * @param  \Closure(): Caller  $caller  Who is calling now, to give the payer's money only to a caller who may see it.
     * @param  LedgerReader  $reader  The ledger.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the payer's money.
     */
    public function __construct(
        private \Closure $caller,
        private LedgerReader $reader,
        private PayerVisibility $visibility,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Payment;
    }

    /**
     * The permission that shows its lines: seeing the person's payments.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentView, Permission::MoneyPaymentMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return false;
    }

    /**
     * The payments the person made and the refunds of them, counted in two statements; none where the caller may not see them, as no line is given.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        if (! $this->visibility->shows(($this->caller)(), $person->publicId())) {
            return 0;
        }

        return CursorPager::cappedCount($this->reader->paymentsOfPayer($person))
            + CursorPager::cappedCount(Refund::query()->whereIn('refunds.payment_id', $this->reader->paymentsOfPayer($person)->select('payments.id')));
    }

    /**
     * The person's payments and refunds of them that the bound lets through, in its direction, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        if (! $this->visibility->shows(($this->caller)(), $person->publicId())) {
            return [];
        }
        $payments = $this->reader->paymentsOfPayer($person);
        $bound->keep($payments, 'payments.created_at', 'payments.public_id');
        $refunds = Refund::query()
            ->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->whereIn('refunds.payment_id', $this->reader->paymentsOfPayer($person)->select('payments.id'))
            ->select(['refunds.*', 'payments.public_id as payment_public_id', 'payments.currency as payment_currency']);
        $bound->keep($refunds, 'refunds.created_at', 'refunds.public_id');
        $lines = [];
        foreach ($bound->ordered($payments, 'payments.created_at', 'payments.public_id')->limit($limit)->get() as $payment) {
            $lines[] = new ActivityLine(
                PaymentActivity::Received,
                $payment->created_at->toDateTimeImmutable(),
                $payment->publicId(),
                [
                    'reference' => LedgerReferences::of($payment->public_id),
                    'amount' => (string) $payment->amount,
                    'currency' => $payment->currency,
                    'method' => $payment->method->value,
                    'receivedOn' => $payment->received_on,
                ],
            );
        }
        $refundRows = array_values($bound->ordered($refunds, 'refunds.created_at', 'refunds.public_id')->limit($limit)->get()->all());
        $totals = $this->reader->refundTotals(array_map(static fn (Refund $refund): int => $refund->id, $refundRows));
        foreach ($refundRows as $refund) {
            $paymentId = (string) $refund->getAttribute('payment_public_id');
            $lines[] = new ActivityLine(
                PaymentActivity::Refunded,
                $refund->created_at->toDateTimeImmutable(),
                $refund->publicId(),
                [
                    'amount' => (string) ($totals[$refund->id] ?? 0),
                    'currency' => (string) $refund->getAttribute('payment_currency'),
                    'paymentId' => $paymentId,
                    'paymentReference' => LedgerReferences::of($paymentId),
                ],
            );
        }
        usort($lines, static fn (ActivityLine $one, ActivityLine $other): int => $bound->compare($one->at, $one->recordId->value, $other->at, $other->recordId->value));

        return array_slice($lines, 0, $limit);
    }
}
