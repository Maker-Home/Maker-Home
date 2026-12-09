<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one writer of the payments to instructors and of their voids (docs/design.md INS-6, P6, P7). The
 * treasurer pays an instructor outside the system and records the payment against the approved lines of
 * earnings it covers; those lines are then paid. Nothing is stored of its amount, which is its lines'
 * total, nor of a line's status.
 *
 * - A payment takes its lines under a lock of their rows, in the order of their row keys, so two payments
 *   of the same lines at once record one, and the other finds them paid. Each line must be the
 *   instructor's, approved, and on no payment that stands, and no reimbursement line voided or that voids
 *   one (PAY-77), since the two net to nothing. The lines are in one currency, and their total
 *   is above nothing: a line below nothing, a correction after a payment, is netted against the others.
 *   Under the lock, a line's payment line names the line of the voided payment before it, where it was
 *   paid before, so the database holds a line of earnings to one payment that stands.
 * - A payment recorded by mistake is voided, once, with a reason, under a lock of its row. It is kept as it
 *   was written, and its lines are owed again.
 *
 * Who did each, a person or an integration key, is written to the pair of columns that keeps it. Each act
 * is audited as every record is. While the migration that adds the tables is pending, nothing is recorded
 * or voided.
 */
final readonly class InstructorPayments
{
    /** The words of a refusal of lines that cannot be paid. */
    public const string NOT_PAYABLE = 'You can only record a payment for approved lines of this instructor that are not paid yet.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each act runs in. Its default connection is asked at each call.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  KeyColumns  $keyColumns  Writes who did an act.
     * @param  InstructorEarningReader  $reader  The reimbursement lines voided, which no payment covers.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PayArrangementTables $tables,
        private KeyColumns $keyColumns,
        private InstructorEarningReader $reader,
    ) {}

    /**
     * Record a payment to an instructor against some of their approved lines.
     *
     * @param  Person  $instructor  Whom it was paid to.
     * @param  list<string>  $earningIds  The public ids of the lines it covers, each once.
     * @param  LedgerOutsideMethod  $method  How it was paid.
     * @param  ?string  $reference  The check's number or the transfer's reference; null for cash given none.
     * @param  string  $paidOn  The day it was paid, `Y-m-d`.
     * @param  ?string  $note  A note; null for none.
     * @param  ActedBy  $by  Who records it: a person or a key.
     * @return InstructorPayment|Refusal A refusal: `unavailable` while the tables are not there;
     *                                   `unknownReference` naming each id that names no line;
     *                                   `earningNotPayable` naming each line that waits, is another
     *                                   person's or is paid already; `malformed` for lines in two
     *                                   currencies; `nothingOwed` where the lines total nothing or less.
     */
    public function record(Person $instructor, array $earningIds, LedgerOutsideMethod $method, ?string $reference, string $paidOn, ?string $note, ActedBy $by): InstructorPayment|Refusal
    {
        if (! $this->tables->paymentsAreThere()) {
            return self::pending('record payments to instructors');
        }

        return $this->connections->connection()->transaction(function () use ($instructor, $earningIds, $method, $reference, $paidOn, $note, $by): InstructorPayment|Refusal {
            $lines = array_values(InstructorEarning::query()->whereIn('public_id', $earningIds)->orderBy('id')->lockForUpdate()->get()->all());
            $byId = [];
            foreach ($lines as $line) {
                $byId[$line->public_id] = $line;
            }
            $unknown = [];
            foreach ($earningIds as $index => $earningId) {
                if (! isset($byId[$earningId])) {
                    $unknown["earningIds.{$index}"] = 'No such line.';
                }
            }
            if ($unknown !== []) {
                return new Refusal(RefusalCode::UnknownReference, 'Some of those lines were not found.', 'An id of earningIds names no line of earnings.', $unknown);
            }
            $keys = array_map(static fn (InstructorEarning $line): int => $line->id, $lines);
            $approved = array_flip(array_map(intval(...), InstructorEarningApproval::query()->whereIn('instructor_earning_id', $keys)->pluck('instructor_earning_id')->all()));
            $last = $this->lastLinesOf($keys);
            $voided = array_flip(array_map(intval(...), InstructorPaymentVoid::query()->whereIn('instructor_payment_id', array_values(array_unique(array_map(static fn (InstructorPaymentLine $paid): int => $paid->instructor_payment_id, $last))))->pluck('instructor_payment_id')->all()));
            $netted = array_flip(array_map(intval(...), $this->reader->voidedReimbursements()->whereIn('id', $keys)->pluck('id')->all()));
            $notPayable = [];
            foreach ($earningIds as $index => $earningId) {
                $line = $byId[$earningId];
                $paid = isset($last[$line->id]) && ! isset($voided[$last[$line->id]->instructor_payment_id]);
                if ($line->person_id !== $instructor->id || ! isset($approved[$line->id]) || $paid || isset($netted[$line->id])) {
                    $notPayable["earningIds.{$index}"] = match (true) {
                        $line->person_id !== $instructor->id => 'This line is for another instructor.',
                        ! isset($approved[$line->id]) => 'This line waits for approval.',
                        isset($netted[$line->id]) => 'This reimbursement was voided, so nothing is owed for it.',
                        default => 'This line is paid already.',
                    };
                }
            }
            if ($notPayable !== []) {
                return new Refusal(RefusalCode::EarningNotPayable, self::NOT_PAYABLE, 'A line of earningIds is not approved, is not the instructor\'s, or is on a payment that is not voided.', $notPayable);
            }
            $currencies = array_values(array_unique(array_map(static fn (InstructorEarning $line): string => $line->currency, $lines)));
            if (count($currencies) > 1) {
                return StandardRefusals::malformed(['earningIds' => 'A payment covers lines of one currency.']);
            }
            if (array_sum(array_map(static fn (InstructorEarning $line): int => $line->amount, $lines)) <= 0) {
                return new Refusal(RefusalCode::NothingOwed, 'These lines total nothing, so there is nothing to pay.', 'The lines named total nothing or less.');
            }
            $payment = new InstructorPayment([
                'person_id' => $instructor->id,
                'method' => $method,
                'reference' => $reference,
                'paid_on' => $paidOn,
                'note' => $note,
                ...$this->keyColumns->columns($by, 'instructor_payments', 'recorded'),
            ]);
            $payment->save();
            foreach ($lines as $line) {
                new InstructorPaymentLine(['instructor_payment_id' => $payment->id, 'instructor_earning_id' => $line->id, 'previous_line_id' => isset($last[$line->id]) ? $last[$line->id]->id : null])->save();
            }

            return $payment;
        });
    }

    /**
     * Void a payment recorded by mistake, once, with a reason, under a lock of its row. The payment is kept
     * as it was written, and its lines are owed again.
     *
     * @param  InstructorPayment  $payment  The payment.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who voids it: a person or a key.
     * @return InstructorPaymentVoid|Refusal A refusal: `unavailable` while the tables are not there;
     *                                       `paymentVoided` for a payment voided already.
     */
    public function void(InstructorPayment $payment, string $reason, ActedBy $by): InstructorPaymentVoid|Refusal
    {
        if (! $this->tables->paymentsAreThere()) {
            return self::pending('void payments to instructors');
        }

        return $this->connections->connection()->transaction(function () use ($payment, $reason, $by): InstructorPaymentVoid|Refusal {
            $locked = InstructorPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (InstructorPaymentVoid::query()->where('instructor_payment_id', $locked->id)->exists()) {
                return new Refusal(RefusalCode::PaymentVoided, 'This payment is voided already.', 'The payment has a void.');
            }
            $void = new InstructorPaymentVoid([
                'instructor_payment_id' => $locked->id,
                'reason' => $reason,
                ...$this->keyColumns->columns($by, 'instructor_payment_voids', 'voided'),
            ]);
            $void->save();

            return $void;
        });
    }

    /**
     * The last payment line of each of some lines of earnings, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, InstructorPaymentLine> By the line of earnings' row key; one never paid is left out.
     */
    private function lastLinesOf(array $earningKeys): array
    {
        $last = [];
        foreach (InstructorPaymentLine::query()->whereIn('instructor_earning_id', $earningKeys)->orderBy('id')->get()->all() as $paid) {
            $last[$paid->instructor_earning_id] = $paid;
        }

        return $last;
    }

    /**
     * The refusal of an act while the tables are not there yet.
     *
     * @param  string  $doing  What the act is, as the words to the caller finish "You can't".
     */
    private static function pending(string $doing): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "You can't {$doing} until the update finishes.", 'The migration that adds the tables of the payments to instructors has not run.');
    }
}
