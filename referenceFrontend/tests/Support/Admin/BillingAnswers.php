<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The answers of billing, recovery, the tax table and discount codes as the contract describes them, for
 * the tests of the admin's pages over them: each a whole record of its schema, built from words so a
 * test can read it, with fields a test names put over the ones given here.
 */
final class BillingAnswers
{
    /**
     * What a billing run did for one payer on one day.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function runEntry(array $fields = []): array
    {
        return [...[
            'onDay' => M::DAY,
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'outcome' => 'charged',
            'invoiceId' => A::id('invoice'),
            'chargeId' => A::id('charge'),
            'chargeState' => 'succeeded',
            'words' => 'Membership dues were invoiced and charged.',
        ], ...$fields];
    }

    /**
     * One payer's renewal expected on a day.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function upcomingRenewal(array $fields = []): array
    {
        return [...[
            'dueOn' => M::DAY,
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'things' => [[
                'type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => 'Sample Plan dues',
                'listPrice' => M::money(5000), 'termStartsOn' => M::DAY, 'termEndsOn' => '2030-02-14',
                'renewsByInvoice' => false, 'renewalHoldReasons' => [],
            ]],
            'listTotal' => M::money(5000),
        ], ...$fields];
    }

    /**
     * A thing billed to a payer, as their account gives it.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function billedThing(array $fields = []): array
    {
        return [...[
            'type' => 'membershipTerm',
            'forId' => A::id('membership'),
            'words' => 'Sample Plan dues',
            'termStartsOn' => M::DAY,
            'termEndsOn' => '2030-02-14',
            'state' => 'Paid',
            'paidThrough' => '2030-02-14',
            'nextDueOn' => '2030-02-15',
            'renewsByInvoice' => false,
            'renewalHoldReasons' => [],
        ], ...$fields];
    }

    /**
     * A membership, as its read gives it.
     *
     * @param  list<string>  $holds  Why its renewal is on hold.
     * @return array<string, mixed>
     */
    public static function membership(array $holds = []): array
    {
        return [
            'id' => A::id('membership'), 'person' => A::personSummary('payer', 'Sample Payer'), 'plan' => ['id' => A::id('plan'), 'name' => 'Sample Plan'],
            'householdId' => null, 'startedOn' => M::DAY, 'paidThrough' => '2030-02-14', 'endsOn' => null, 'canceledAt' => null,
            'standing' => 'good', 'assignedWithoutCharge' => false, 'assignment' => null, 'endReason' => null, 'inChargeElsewhere' => false, 'lastBroughtAt' => null,
            'pendingPlanChange' => null, 'renewalHoldReasons' => $holds, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A case of a failed payment.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function recoveryCase(string $word, array $fields = []): array
    {
        return [...[
            'id' => A::id($word),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'type' => 'membershipTerm',
            'forId' => A::id('membership'),
            'words' => 'Sample Plan dues',
            'cause' => 'tryAgainLater',
            'standing' => 'retrying',
            'openedAt' => A::MOMENT,
            'dueOn' => '2030-01-08',
            'owed' => M::money(5000),
            'lines' => [['invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'words' => 'Sample Plan dues', 'owed' => M::money(5000)]],
            'charges' => [['chargeId' => A::id('charge'), 'state' => 'failed', 'amount' => M::money(5000), 'orderedAt' => A::MOMENT, 'failureReason' => 'tryAgainLater']],
            'nextRetryOn' => '2030-01-18',
            'held' => false,
            'closedAt' => null,
        ], ...$fields];
    }

    /**
     * The tax table: one class, untaxed, with a rate of its sales tax, and two types of line, one in it.
     *
     * @param  array<string, mixed>  $classFields  Fields of the class over these.
     * @return array<string, mixed>
     */
    public static function taxTable(array $classFields = []): array
    {
        return [
            'classes' => [self::taxClass($classFields)],
            'lineTypes' => [
                ['lineType' => 'membershipTerm', 'taxClassKey' => null],
                ['lineType' => 'materialsFee', 'taxClassKey' => 'goods'],
            ],
        ];
    }

    /**
     * A class of the tax table.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function taxClass(array $fields = []): array
    {
        return [...[
            'key' => 'goods',
            'name' => 'Goods',
            'taxed' => false,
            'advisedBy' => null,
            'taxes' => [['name' => 'State sales tax', 'rateMillionths' => 60000, 'startsOn' => '2000-01-01']],
            'updatedAt' => A::MOMENT,
        ], ...$fields];
    }

    /**
     * A service, as the list of services gives it to a person who may manage services.
     *
     * @param  ?string  $taxClassKey  The class it is set apart in; null for none.
     * @return array<string, mixed>
     */
    public static function item(?string $taxClassKey = null): array
    {
        $item = [
            'id' => A::id('item'), 'name' => 'Sample Locker', 'description' => null, 'donation' => false, 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0,
            'offered' => true, 'prices' => [], 'pictures' => [], 'units' => 4, 'freeUnits' => 2, 'waitlistLength' => 0, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];

        return $taxClassKey === null ? $item : [...$item, 'taxClassKey' => $taxClassKey];
    }

    /**
     * A discount code.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function discountCode(string $word, array $fields = []): array
    {
        return [...[
            'id' => A::id($word),
            'code' => 'SAMPLE-CODE',
            'words' => 'Sample discount',
            'lineType' => 'membershipTerm',
            'amountOff' => M::money(1000),
            'shareOffMillionths' => null,
            'forPersonId' => null,
            'usesAllowed' => 10,
            'usesPerPerson' => 1,
            'uses' => 3,
            'startsOn' => '2000-01-01',
            'endsOn' => null,
            'endedAt' => null,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
        ], ...$fields];
    }

    /**
     * One use of a discount code claimed by an order.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function claim(string $word, array $fields = []): array
    {
        return [...[
            'id' => A::id($word),
            'discountCodeId' => A::id('code'),
            'payerId' => A::id('payer'),
            'orderType' => 'purchase',
            'orderReference' => A::id('purchase'),
            'counts' => true,
            'claimedAt' => A::MOMENT,
            'releasedAt' => null,
        ], ...$fields];
    }

    /**
     * A request that a person save a payment method.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function methodRequest(string $word, array $fields = []): array
    {
        return [...[
            'id' => A::id($word),
            'person' => A::personSummary('payer', 'Sample Payer'),
            'reason' => 'pluginClosing',
            'requestedAt' => A::MOMENT,
            'savedAt' => null,
            'state' => 'pending',
            'linkOpenedAt' => null,
            'linkExpiresAt' => null,
        ], ...$fields];
    }
}
