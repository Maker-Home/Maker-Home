<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * Answers of the item operations as the contract gives them, for the tests of the admin's and the
 * member's items pages: an item with its terms, a unit, a holding, a take and its preview, and the plans
 * and certifications its units may be included with. Each id is
 * made from a word ({@see A::id()}), so a test can read it.
 */
final class ItemAnswers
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
     * An item.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function item(string $word, string $name, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'name' => $name, 'description' => null, 'donation' => false, 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * 86400,
            'offered' => true, 'prices' => [self::term($word.'M', 'monthly', 500), self::term($word.'Y', 'yearly', 5000)], 'pictures' => [],
            'units' => 10, 'freeUnits' => 3, 'waitlistLength' => 0, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields,
        ];
    }

    /**
     * One term of an item.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $term  `monthly` or `yearly`.
     * @param  int  $cents  The price of one term.
     * @param  bool  $offered  Whether it is offered now.
     * @return array<string, mixed>
     */
    public static function term(string $word, string $term, int $cents, bool $offered = true): array
    {
        return ['id' => A::id($word), 'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'term' => $term, 'price' => self::money($cents), 'offered' => $offered];
    }

    /**
     * A unit of an item.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $itemWord  Its item's id's word.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function unit(string $word, string $itemWord, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'itemId' => A::id($itemWord), 'number' => '14', 'location' => 'Rack B', 'held' => false, 'retiredAt' => null,
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields];
    }

    /**
     * A holding of an item.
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
            'id' => A::id($word),
            'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'holder' => A::personSummary($holderWord, $holderName), 'payer' => A::personSummary($holderWord, $holderName),
            'item' => ['id' => A::id('tote'), 'etag' => '"r98722a02cfd2ae5ea040b00767701797"', 'name' => 'Storage bin', 'donation' => false], 'term' => 'monthly', 'amount' => self::money(500),
            'unit' => ['id' => A::id('unit'), 'etag' => '"r2c563ce828141ae4bdccba9a5cc7c3b5"', 'number' => '14', 'location' => 'Rack B'], 'state' => 'active',
            'startedOn' => self::day('-14 days'), 'paidThrough' => self::day('+16 days'), 'nextDueOn' => self::day('+17 days'), 'endingAskedAt' => null, 'unitReleasedAt' => null,
            'billedBy' => 'here', 'assignedWithoutCharge' => false, 'assignmentReason' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
            'includedWith' => null, 'graceEndsOn' => self::day('+30 days'), 'renewable' => false, ...$fields,
        ];
    }

    /**
     * A plan, as listPlans answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    public static function plan(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'name' => $name, 'price' => self::money(2500), 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 14 * 86400,
            'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []];
    }

    /**
     * What an answer says a holding or a take is included with: a plan.
     *
     * @param  string  $word  The plan's id's word.
     * @param  string  $name  The plan's name.
     * @return array<string, mixed>
     */
    public static function includedWithPlan(string $word, string $name): array
    {
        return ['type' => 'plan', 'plan' => ['id' => A::id($word), 'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'name' => $name]];
    }

    /**
     * What an answer says a holding or a take is included with: a role or a certification.
     *
     * @param  string  $type  `role` or `certification`.
     * @param  string  $word  The record's id's word.
     * @param  string  $name  The record's name.
     * @return array<string, mixed>
     */
    public static function includedWith(string $type, string $word, string $name): array
    {
        return ['type' => $type, $type => ['id' => A::id($word), 'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'name' => $name]];
    }

    /**
     * A certification, as listCertifications answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was retired; null while it counts.
     * @return array<string, mixed>
     */
    public static function certification(string $word, string $name, ?string $retiredAt = null): array
    {
        return ['id' => A::id($word), 'etag' => '"re02f687e672d832ab93a10a88ae55fe3"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'requiresIdCheck' => false, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'],
            'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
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
        return ['id' => A::id('charge'), 'etag' => '"r2fee38783d9f256ca6563fb641a5f9c2"', 'payer' => A::personSummary($payerWord, 'Sample Member'), 'state' => $state, 'stuck' => false, 'amount' => self::money(250),
            'description' => 'Storage bin', 'lines' => [], 'paymentMethodId' => A::id('method'), 'orderedAt' => A::MOMENT, 'settledAt' => null,
            'paymentId' => null, 'failureReason' => $reason, 'orderedByPersonId' => null, 'purchaseId' => null];
    }

    /**
     * What taking an item now would charge.
     *
     * @param  int  $total  The total, in cents.
     * @param  ?int  $freeUnits  How many units are free.
     * @return array<string, mixed>
     */
    public static function preview(int $total, ?int $freeUnits = 3): array
    {
        return ['startsOn' => self::day('+0 days'), 'endsOn' => self::day('+16 days'), 'priceBeforeTax' => self::money($total), 'tax' => self::money(0), 'total' => self::money($total),
            'charges' => $total > 0, 'freeUnits' => $freeUnits, 'includedWith' => null, 'creditApplied' => self::money(0), 'amountDue' => self::money($total)];
    }
}
