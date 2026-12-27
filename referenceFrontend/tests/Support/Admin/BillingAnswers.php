<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\IncludedPages;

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
        return ['etag' => '"rc14ac1e93914305839f6de38dc570f26"', ...[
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
        return ['etag' => '"r6c88c0d3c420ca7bcc365bc8021e89dc"', ...[
            'dueOn' => M::DAY,
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'things' => [[
                'type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => 'Sample Plan dues',
                'listPrice' => M::money(5000), 'termStartsOn' => M::DAY, 'termEndsOn' => '2030-02-14',
                'freeMonth' => false, 'renewsByInvoice' => false, 'renewalHoldReasons' => [],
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
            'etag' => '"re96b14bbab372c4018efd11426225b9b"',
            'type' => 'membershipTerm',
            'forId' => A::id('membership'),
            'words' => 'Sample Plan dues',
            'termStartsOn' => M::DAY,
            'termEndsOn' => '2030-02-14',
            'state' => 'Paid',
            'paidThrough' => '2030-02-14',
            'nextDueOn' => '2030-02-15',
            'nextChargedOn' => '2030-02-15',
            'renewsByInvoice' => false,
            'renewalHoldReasons' => [],
        ], ...$fields];
    }

    /**
     * The paths of the lists a payer's Billing tab reads beside their account, in the order it reads them:
     * the saved methods, the recurring items, the invoices, the payments, the cases and the credit paid out.
     *
     * @param  string  $word  The payer's id's word.
     * @return list<string>
     */
    public static function payerLists(string $word = 'payer'): array
    {
        $person = '/api/v1/people/'.A::id($word);

        return [$person.'/paymentMethods', $person.'/recurringItems', $person.'/invoices', $person.'/payments', $person.'/recoveryCases', $person.'/creditPayoutOrders'];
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
            'id' => A::id('membership'),
            'etag' => '"r0fad82630185a448ef97b8e568992d3f"', 'person' => A::personSummary('payer', 'Sample Payer'), 'plan' => ['id' => A::id('plan'), 'etag' => '"ra622aef69d2157cc850019686edf30cf"', 'name' => 'Sample Plan'],
            'householdId' => null, 'startedOn' => M::DAY, 'paidThrough' => '2030-02-14', 'endsOn' => null, 'canceledAt' => null,
            'status' => 'good', 'firstTermStartsAfterProgram' => null, 'firstTermStartsBy' => null, 'assignedWithoutCharge' => false, 'assignment' => null, 'endReason' => null, 'inChargeElsewhere' => false, 'lastBroughtAt' => null,
            'freeMonthsLeft' => 0, 'pendingPlanChange' => null, 'renewalHoldReasons' => $holds, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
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
        return IncludedPages::fold(['etag' => '"r133e6d80b3de0ec06c8a382d938baa87"', ...[
            'id' => A::id($word),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'type' => 'membershipTerm',
            'forId' => A::id('membership'),
            'words' => 'Sample Plan dues',
            'cause' => 'tryAgainLater',
            'state' => 'retrying',
            'openedAt' => A::MOMENT,
            'dueOn' => '2030-01-08',
            'owed' => M::money(5000),
            'lines' => [['etag' => '"rf533652a3f401385734f6f9400a0981b"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'words' => 'Sample Plan dues', 'owed' => M::money(5000)]],
            'charges' => [['etag' => '"rc48a71fddde9ddb733ed606085324f20"', 'chargeId' => A::id('charge'), 'state' => 'failed', 'amount' => M::money(5000), 'orderedAt' => A::MOMENT, 'failureReason' => 'tryAgainLater']],
            'nextRetryOn' => '2030-01-18',
            'held' => false,
            'closedAt' => null,
        ], ...$fields], ['lines', 'charges']);
    }

    /**
     * The tax table: two types of line, one in the class {@see self::taxClasses()} gives.
     *
     * @return array<string, mixed>
     */
    public static function taxTable(): array
    {
        return [
            'etag' => '"rec04b7440f97385a14beccc1fa7a14dd"',
            'lineTypes' => [
                ['lineType' => 'membershipTerm', 'taxClassKey' => null],
                ['lineType' => 'materialsFee', 'taxClassKey' => 'goods'],
            ],
        ];
    }

    /**
     * The one page of the tax classes: the classes given, or one class, untaxed, with a rate of its sales tax.
     *
     * @param  array<string, mixed>  $classFields  Fields of the one class over these, where no classes are given.
     * @param  ?list<array<string, mixed>>  $classes  The classes, in place of the one.
     * @return array<string, mixed>
     */
    public static function taxClasses(array $classFields = [], ?array $classes = null): array
    {
        return ['items' => $classes ?? [self::taxClass($classFields)], 'nextCursor' => null, 'previousCursor' => null];
    }

    /**
     * A class of the tax table.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function taxClass(array $fields = []): array
    {
        return ['etag' => '"rf3ffcb54bb4c5a49e112a3b9e0b9d9af"', ...[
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
            'id' => A::id('item'),
            'etag' => '"r0bdde19c240f4a2d347413c68305955d"', 'name' => 'Sample Cubby', 'description' => null, 'donation' => false, 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0, 'clearDays' => 30,
            'offered' => true, 'shownInStore' => true, 'prices' => [], 'pictures' => [], 'units' => 4, 'freeUnits' => 2, 'waitlistLength' => 0, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];

        return $taxClassKey === null ? $item : ['etag' => '"r0567e38cf9623be0ce4d07202d011855"', ...$item, 'taxClassKey' => $taxClassKey];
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
        return IncludedPages::fold(['etag' => '"r34fe921003864d9c64197d3beda3c039"', ...[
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
            'affiliationType' => null,
            'appliesByItself' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
        ], ...$fields], ['claims']);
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
        return ['etag' => '"rbd000d50627fbe0d60663b9e580abfdd"', ...[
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
}
