<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Http\Resources\InstructorPay\EarningInstructor;
use App\Http\Resources\InstructorPay\InstructorEarning as EarningAnswer;
use App\Http\Resources\InstructorPay\InstructorPayment as Answer;
use App\Http\Resources\InstructorPay\InstructorPaymentDue;
use App\Http\Resources\InstructorPay\InstructorPaymentVoid as VoidAnswer;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Memberships\Money as Amount;

/**
 * The answers of the payments to instructors (docs/design.md INS-6, P6): each payment with its lines in
 * full, its amount, their total, who recorded it and its void; and what each instructor is owed and not
 * paid yet, by currency. Each is read in a fixed number of statements however many payments or lines it
 * holds.
 */
final readonly class InstructorPaymentAnswers
{
    /**
     * @param  InstructorEarningReader  $earnings  The lines owed.
     * @param  InstructorEarningAnswers  $earningAnswers  The answer of each line.
     * @param  IntegrationKeyService  $keys  The public id of a key that recorded or voided a payment.
     */
    public function __construct(
        private InstructorEarningReader $earnings,
        private InstructorEarningAnswers $earningAnswers,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one payment.
     *
     * @param  InstructorPayment  $payment  The payment.
     */
    public function one(InstructorPayment $payment): Answer
    {
        return $this->of([$payment])[0];
    }

    /**
     * The answers for some payments, in the order given.
     *
     * @param  list<InstructorPayment>  $payments  The payments.
     * @return list<Answer>
     *
     * @throws \LogicException When a payment has no line or names a person not on record, which the writer never leaves.
     */
    public function of(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $paymentKeys = array_map(static fn (InstructorPayment $payment): int => $payment->id, $payments);
        $lines = array_values(InstructorPaymentLine::query()->whereIn('instructor_payment_id', $paymentKeys)->orderBy('id')->get()->all());
        $voids = [];
        foreach (InstructorPaymentVoid::query()->whereIn('instructor_payment_id', $paymentKeys)->get()->all() as $void) {
            $voids[$void->instructor_payment_id] = $void;
        }
        $earnings = array_values(InstructorEarning::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorPaymentLine $line): int => $line->instructor_earning_id, $lines))))->orderBy('id')->get()->all());
        $earningAnswers = [];
        foreach ($this->earningAnswers->of($earnings) as $index => $answer) {
            $earningAnswers[$earnings[$index]->id] = ['line' => $earnings[$index], 'answer' => $answer];
        }
        $byPayment = [];
        foreach ($lines as $line) {
            $byPayment[$line->instructor_payment_id][] = $earningAnswers[$line->instructor_earning_id];
        }
        $personKeys = [];
        $keyKeys = [];
        foreach ($payments as $payment) {
            $personKeys[] = $payment->person_id;
            $personKeys[] = $payment->recorded_by_person_id;
            $keyKeys[] = $payment->recorded_by_integration_key_id;
        }
        foreach ($voids as $void) {
            $personKeys[] = $void->voided_by_person_id;
            $keyKeys[] = $void->voided_by_integration_key_id;
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_filter($personKeys, static fn (?int $key): bool => $key !== null))))->get()->all() as $person) {
            $people[$person->id] = $person;
        }
        $keyIds = $this->keys->publicIdsOf($keyKeys);

        return array_map(static function (InstructorPayment $payment) use ($byPayment, $voids, $people, $keyIds): Answer {
            $covered = $byPayment[$payment->id] ?? throw new \LogicException('A payment to an instructor always covers a line.');
            $instructor = $people[$payment->person_id] ?? throw new \LogicException('An instructor paid is never removed.');
            $recordedBy = $payment->recorded_by_person_id === null ? null : ($people[$payment->recorded_by_person_id] ?? null);
            $void = $voids[$payment->id] ?? null;
            $voidedBy = $void?->voided_by_person_id === null ? null : ($people[$void->voided_by_person_id] ?? null);

            return new Answer(
                $payment->publicId(),
                EarningInstructor::of($instructor),
                $payment->method,
                $payment->reference,
                $payment->paid_on,
                $payment->note,
                Money::of(self::totalOf(array_map(static fn (array $one): InstructorEarning => $one['line'], $covered))),
                array_map(static fn (array $one): EarningAnswer => $one['answer'], $covered),
                $payment->created_at,
                $recordedBy === null ? null : PersonSummary::of($recordedBy),
                $payment->recorded_by_integration_key_id === null ? null : ($keyIds[$payment->recorded_by_integration_key_id] ?? null),
                $void === null ? null : new VoidAnswer(
                    $void->reason,
                    $void->created_at,
                    $voidedBy === null ? null : PersonSummary::of($voidedBy),
                    $void->voided_by_integration_key_id === null ? null : ($keyIds[$void->voided_by_integration_key_id] ?? null),
                ),
            );
        }, $payments);
    }

    /**
     * What each instructor is owed and not paid yet: one item for each instructor and currency whose
     * approved lines on no payment that stands are not of nothing, by the instructor's name.
     *
     * @return list<InstructorPaymentDue>
     *
     * @throws \LogicException When a line names a person not on record, which a merge never leaves.
     */
    public function due(): array
    {
        $lines = array_values($this->earnings->owed()->get()->all());
        if ($lines === []) {
            return [];
        }
        $answers = $this->earningAnswers->of($lines);
        $groups = [];
        foreach ($lines as $index => $line) {
            $groups[$line->person_id.':'.$line->currency][] = ['line' => $line, 'answer' => $answers[$index]];
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorEarning $line): int => $line->person_id, $lines))))->get()->all() as $person) {
            $people[$person->id] = $person;
        }
        $items = [];
        foreach ($groups as $group) {
            $first = $group[0]['line'];
            $person = $people[$first->person_id] ?? throw new \LogicException('An instructor of a line of earnings is never removed.');
            $total = self::totalOf(array_map(static fn (array $one): InstructorEarning => $one['line'], $group));
            $items[] = ['person' => $person, 'currency' => $first->currency, 'due' => new InstructorPaymentDue(
                EarningInstructor::of($person),
                Money::of($total),
                $total->amount > 0,
                array_map(static fn (array $one): EarningAnswer => $one['answer'], $group),
            )];
        }
        usort($items, static fn (array $one, array $other): int => [$one['person']->display_name, $one['person']->id, $one['currency']] <=> [$other['person']->display_name, $other['person']->id, $other['currency']]);

        return array_map(static fn (array $item): InstructorPaymentDue => $item['due'], $items);
    }

    /**
     * What some lines of one currency total.
     *
     * @param  non-empty-list<InstructorEarning>  $lines  The lines.
     */
    private static function totalOf(array $lines): Amount
    {
        return new Amount(array_sum(array_map(static fn (InstructorEarning $line): int => $line->amount, $lines)), $lines[0]->currency);
    }
}
