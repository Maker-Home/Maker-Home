<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * Answers of the service operations as the contract gives them, for the tests of the admin's and the
 * member's services pages: a service with its terms, a unit, a holding, a take and its preview. Each id is
 * made from a word ({@see A::id()}), so a test can read it.
 */
final class ServiceAnswers
{
    /**
     * A day relative to the moment the answers are made at ({@see A::MOMENT}), as the API writes a day.
     *
     * @param  string  $relative  Such as `+16 days`.
     */
    public static function day(string $relative): string
    {
        return new \DateTimeImmutable(A::MOMENT)->modify($relative)->format('Y-m-d');
    }

    /**
     * An amount in US dollars, in cents.
     *
     * @param  int  $cents  The amount.
     * @return array{amount: int, currency: string}
     */
    public static function money(int $cents): array
    {
        return ['amount' => $cents, 'currency' => 'USD'];
    }

    /**
     * A service.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function service(string $word, string $name, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'name' => $name, 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * 86400,
            'offered' => true, 'terms' => [self::term($word.'M', 'monthly', 500), self::term($word.'Y', 'yearly', 5000)],
            'units' => 10, 'freeUnits' => 3, 'waitlistLength' => 0, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields,
        ];
    }

    /**
     * One term of a service.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $term  `monthly` or `yearly`.
     * @param  int  $cents  The price of one term.
     * @param  bool  $offered  Whether it is offered now.
     * @return array<string, mixed>
     */
    public static function term(string $word, string $term, int $cents, bool $offered = true): array
    {
        return ['id' => A::id($word), 'term' => $term, 'price' => self::money($cents), 'offered' => $offered];
    }

    /**
     * A unit of a service.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $serviceWord  Its service's id's word.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function unit(string $word, string $serviceWord, array $fields = []): array
    {
        return ['id' => A::id($word), 'serviceId' => A::id($serviceWord), 'number' => '14', 'location' => 'Rack B', 'held' => false, 'retiredAt' => null,
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields];
    }

    /**
     * A holding of a service.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $holderWord  Its holder's id's word.
     * @param  string  $holderName  Its holder's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function holding(string $word, string $holderWord, string $holderName, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'holder' => A::personSummary($holderWord, $holderName), 'payer' => A::personSummary($holderWord, $holderName),
            'serviceId' => A::id('tote'), 'serviceName' => 'Storage tote', 'term' => 'monthly',
            'unit' => ['id' => A::id('unit'), 'number' => '14', 'location' => 'Rack B'], 'state' => 'active',
            'startedOn' => self::day('-14 days'), 'paidThrough' => self::day('+16 days'), 'nextDueOn' => self::day('+17 days'), 'endingAskedAt' => null, 'unitReleasedAt' => null,
            'billedBy' => 'here', 'assignedWithoutCharge' => false, 'assignmentReason' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields,
        ];
    }

    /**
     * A charge ordered for a take.
     *
     * @param  string  $state  Its state.
     * @param  string  $payerWord  Its payer's id's word.
     * @param  ?string  $reason  Why it failed.
     * @return array<string, mixed>
     */
    public static function charge(string $state, string $payerWord, ?string $reason = null): array
    {
        return ['id' => A::id('charge'), 'payer' => A::personSummary($payerWord, 'Sample Member'), 'state' => $state, 'stuck' => false, 'amount' => self::money(250),
            'description' => 'Storage tote', 'lines' => [], 'paymentMethodId' => A::id('method'), 'orderedAt' => A::MOMENT, 'settledAt' => null,
            'paymentId' => null, 'failureReason' => $reason, 'orderedByPersonId' => null, 'purchaseId' => null];
    }

    /**
     * What taking a service now would charge.
     *
     * @param  int  $total  The total, in cents.
     * @param  ?int  $freeUnits  How many units are free.
     * @return array<string, mixed>
     */
    public static function preview(int $total, ?int $freeUnits = 3): array
    {
        return ['startsOn' => self::day('+0 days'), 'endsOn' => self::day('+16 days'), 'priceBeforeTax' => self::money($total), 'tax' => self::money(0), 'total' => self::money($total),
            'charges' => $total > 0, 'freeUnits' => $freeUnits];
    }
}
