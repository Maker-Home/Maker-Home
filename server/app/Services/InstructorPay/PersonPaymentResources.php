<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Http\Resources\InstructorPay\PersonEarning as EarningResource;
use App\Http\Resources\InstructorPay\PersonPayment as PersonPaymentResource;
use App\Http\Resources\InstructorPay\PersonPaymentDue;
use App\Http\Resources\InstructorPay\PersonPaymentVoid as VoidResource;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonPayment;
use App\Models\InstructorPay\PersonPaymentLine;
use App\Models\InstructorPay\PersonPaymentVoid;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Memberships\Money as Amount;

/**
 * The answers of the person payments (docs/design.md INS-6, P6): each payment with its lines in
 * full, its amount, their total, who recorded it and its void; and what each instructor is owed and not
 * paid yet, by currency. Each is read in a fixed number of statements however many payments or lines it
 * holds.
 */
final readonly class PersonPaymentResources
{
    /**
     * @param  PersonEarningReader  $earnings  The lines owed.
     * @param  PersonEarningResources  $earningResources  The answer of each line.
     * @param  IntegrationKeyService  $keys  The public id of a key that recorded or voided a payment.
     */
    public function __construct(
        private PersonEarningReader $earnings,
        private PersonEarningResources $earningResources,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one payment.
     *
     * @param  PersonPayment  $payment  The payment.
     */
    public function one(PersonPayment $payment): PersonPaymentResource
    {
        return $this->of([$payment])[0];
    }

    /**
     * The answers for some payments, in the order given.
     *
     * @param  list<PersonPayment>  $payments  The payments.
     * @return list<PersonPaymentResource>
     *
     * @throws \LogicException When a payment has no line or names a person not on record, which the writer never leaves.
     */
    public function of(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $paymentKeys = array_map(static fn (PersonPayment $payment): int => $payment->id, $payments);
        $lines = array_values(PersonPaymentLine::query()->whereIn('person_payment_id', $paymentKeys)->orderBy('id')->get()->all());
        $voids = [];
        foreach (PersonPaymentVoid::query()->whereIn('person_payment_id', $paymentKeys)->get()->all() as $void) {
            $voids[$void->person_payment_id] = $void;
        }
        $earnings = array_values(PersonEarning::query()->whereKey(array_values(array_unique(array_map(static fn (PersonPaymentLine $line): int => $line->person_earning_id, $lines))))->orderBy('id')->get()->all());
        $earningResources = [];
        foreach ($this->earningResources->of($earnings) as $index => $answer) {
            $earningResources[$earnings[$index]->id] = ['line' => $earnings[$index], 'answer' => $answer];
        }
        $byPayment = [];
        foreach ($lines as $line) {
            $byPayment[$line->person_payment_id][] = $earningResources[$line->person_earning_id];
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
        $keyIds = $this->keys->referencesOf($keyKeys);

        return array_map(static function (PersonPayment $payment) use ($byPayment, $voids, $people, $keyIds): PersonPaymentResource {
            $covered = $byPayment[$payment->id] ?? throw new \LogicException('A person payment always covers a line.');
            $instructor = $people[$payment->person_id] ?? throw new \LogicException('An instructor paid is never removed.');
            $recordedBy = $payment->recorded_by_person_id === null ? null : ($people[$payment->recorded_by_person_id] ?? null);
            $void = $voids[$payment->id] ?? null;
            $voidedBy = $void?->voided_by_person_id === null ? null : ($people[$void->voided_by_person_id] ?? null);

            return new PersonPaymentResource(
                $payment->publicId(),
                Reference::of($instructor),
                $payment->method,
                $payment->reference,
                $payment->paid_on,
                $payment->note,
                Money::of(self::totalOf(array_map(static fn (array $one): PersonEarning => $one['line'], $covered))),
                array_map(static fn (array $one): EarningResource => $one['answer'], $covered),
                $payment->created_at,
                $recordedBy === null ? null : Reference::of($recordedBy),
                $payment->recorded_by_integration_key_id === null ? null : ($keyIds[$payment->recorded_by_integration_key_id] ?? null),
                $void === null ? null : new VoidResource(
                    $void->reason,
                    $void->created_at,
                    $voidedBy === null ? null : Reference::of($voidedBy),
                    $void->voided_by_integration_key_id === null ? null : ($keyIds[$void->voided_by_integration_key_id] ?? null),
                ),
            );
        }, $payments);
    }

    /**
     * What each instructor is owed and not paid yet: one item for each instructor and currency whose
     * approved lines on no payment that stands are not of nothing, by the instructor's name.
     *
     * @return list<PersonPaymentDue>
     *
     * @throws \LogicException When a line names a person not on record, which a merge never leaves.
     */
    public function due(): array
    {
        $lines = array_values($this->earnings->owed()->get()->all());
        if ($lines === []) {
            return [];
        }
        $resources = $this->earningResources->of($lines);
        $groups = [];
        foreach ($lines as $index => $line) {
            $groups[$line->person_id.':'.$line->currency][] = ['line' => $line, 'answer' => $resources[$index]];
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (PersonEarning $line): int => $line->person_id, $lines))))->get()->all() as $person) {
            $people[$person->id] = $person;
        }
        $items = [];
        foreach ($groups as $group) {
            $first = $group[0]['line'];
            $person = $people[$first->person_id] ?? throw new \LogicException('An instructor of a line of earnings is never removed.');
            $total = self::totalOf(array_map(static fn (array $one): PersonEarning => $one['line'], $group));
            $items[] = ['person' => $person, 'currency' => $first->currency, 'due' => new PersonPaymentDue(
                Reference::of($person),
                Money::of($total),
                $total->amount > 0,
                array_map(static fn (array $one): EarningResource => $one['answer'], $group),
            )];
        }
        usort($items, static fn (array $one, array $other): int => [$one['person']->display_name, $one['person']->id, $one['currency']] <=> [$other['person']->display_name, $other['person']->id, $other['currency']]);

        return array_map(static fn (array $item): PersonPaymentDue => $item['due'], $items);
    }

    /**
     * What some lines of one currency total.
     *
     * @param  non-empty-list<PersonEarning>  $lines  The lines.
     */
    private static function totalOf(array $lines): Amount
    {
        return new Amount(array_sum(array_map(static fn (PersonEarning $line): int => $line->amount, $lines)), $lines[0]->currency);
    }
}
