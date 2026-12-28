<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;

/**
 * The answers of the ledger, the payments and the payment reports as the contract describes them, for
 * the tests of the admin's money screens: each a whole record of its schema, built from words so a test
 * can read it, with fields a test names put over the ones given here.
 */
final class MoneyAnswers
{
    /** The day the samples were received, raised or due on. */
    public const string DAY = '2030-01-15';

    /**
     * An amount in dollars.
     *
     * @param  int  $cents  Its minor units.
     * @return array{amount: int, currency: string}
     */
    public static function money(int $cents): array
    {
        return ['amount' => $cents, 'currency' => 'USD'];
    }

    /**
     * A payment.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function payment(string $word, array $fields = []): array
    {
        return IncludedPages::fold(['etag' => '"r12e29e6413d02199a6be39789d12ee38"', ...[
            'id' => A::id($word),
            'reference' => 'P-'.strtoupper(substr($word, 0, 6)),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'method' => 'plugin',
            'amount' => self::money(5000),
            'receivedOn' => self::DAY,
            'note' => null,
            'paidLines' => [self::paidLine('invoice', 'line', 5000)],
            'refunds' => [],
            'refunded' => self::money(0),
            'leftAsCredit' => self::money(0),
            'awaitingDecision' => false,
            'broughtByImport' => false,
            'recordedByPersonId' => null,
            'purchase' => null,
            'chargeId' => null,
            'voidedAt' => null,
            'voidReason' => null,
        ], ...$fields], ['paidLines', 'refunds', 'openRefundOrders']);
    }

    /**
     * One line a payment paid.
     *
     * @param  string  $invoiceWord  Its invoice's id's word.
     * @param  string  $lineWord  The line's id's word.
     * @param  int  $cents  What the payment paid of it.
     * @return array<string, mixed>
     */
    public static function paidLine(string $invoiceWord, string $lineWord, int $cents): array
    {
        return [
            'etag' => '"r325dee39c32f2c3c2fe49327bec034a5"',
            'invoiceId' => A::id($invoiceWord),
            'invoiceReference' => 'I-'.strtoupper(substr($invoiceWord, 0, 6)),
            'lineId' => A::id($lineWord),
            'type' => 'membershipTerm',
            'words' => 'Sample dues',
            'amount' => self::money($cents),
            'taxes' => [],
        ];
    }

    /**
     * A refund of a payment, on the ledger.
     *
     * @param  string  $word  Its id's word.
     * @param  int  $cents  What it gave back.
     * @param  ?string  $disputeWord  The word of the dispute it answers, or null.
     * @return array<string, mixed>
     */
    public static function refund(string $word, int $cents, ?string $disputeWord = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r248942adc6428ee3d481fc69c6c0596d"',
            'amount' => self::money($cents),
            'reason' => 'A sample reason.',
            'createdAt' => A::MOMENT,
            'givenBackOn' => null,
            'disputeId' => $disputeWord === null ? null : A::id($disputeWord),
            'unappliedAmount' => self::money(0),
        ];
    }

    /**
     * An adjustment of one line of an invoice, as making it answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $invoiceWord  The word of the invoice's id.
     * @param  string  $lineWord  The word of the line's id.
     * @param  string  $type  `waive` or `void`.
     * @param  int  $cents  What it took off.
     * @return array<string, mixed>
     */
    public static function adjustment(string $word, string $invoiceWord, string $lineWord, string $type, int $cents): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r5d0c8f1a7e3b2946c1d8a0f4e7b3c925"',
            'invoiceId' => A::id($invoiceWord),
            'lineId' => A::id($lineWord),
            'type' => $type,
            'amount' => self::money($cents),
            'reason' => 'A sample reason.',
            'createdAt' => A::MOMENT,
        ];
    }

    /**
     * An order to give money back.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function refundOrder(string $word, array $fields = []): array
    {
        return IncludedPages::fold(['etag' => '"rf8fad77fb6aa89f2452e0fe2feca1a81"', ...[
            'id' => A::id($word),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'paymentId' => A::id('payment'),
            'amount' => self::money(5000),
            'creditAmount' => self::money(0),
            'lines' => [['etag' => '"r5c1f0e2d3b4a59687766554433221100"', 'lineId' => A::id('line'), 'amount' => self::money(5000)]],
            'reason' => 'The class was canceled.',
            'state' => 'awaitingConfirmation',
            'stuck' => false,
            'orderedAt' => A::MOMENT,
            'confirmedAt' => null,
            'settledAt' => null,
            'givenBackOn' => null,
            'failureReason' => null,
            'refundId' => null,
            'movesPaidThroughBack' => false,
            'orderedByPersonId' => null,
            'confirmedByPersonId' => null,
            'reportedOutcome' => null,
        ], ...$fields], ['lines']);
    }

    /**
     * A charge.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function charge(string $word, array $fields = []): array
    {
        return IncludedPages::fold(['etag' => '"r3309f909cafd5e208f46893f329624c4"', ...[
            'id' => A::id($word),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'state' => 'succeeded',
            'stuck' => false,
            'amount' => self::money(1800),
            'description' => 'Sample charge',
            'lines' => [['etag' => '"r6d2e1f3c4b5a69788877665544332211"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'amount' => self::money(1800)]],
            'paymentMethodId' => null,
            'orderedAt' => A::MOMENT,
            'settledAt' => A::MOMENT,
            'paymentId' => A::id('payment'),
            'failureReason' => null,
            'orderedByPersonId' => null,
            'reportedOutcome' => null,
            'purchaseId' => null,
        ], ...$fields], ['lines']);
    }

    /**
     * An invoice.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function invoice(string $word, array $fields = []): array
    {
        return ['etag' => '"r602bd1deaec9159cc116cad912a090ff"', ...[
            'id' => A::id($word),
            'reference' => 'I-'.strtoupper(substr($word, 0, 6)),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'reassigned' => false,
            'type' => 'byHand',
            'state' => 'open',
            'reason' => 'A blade broken in use.',
            'raisedAt' => A::MOMENT,
            'dueOn' => self::DAY,
            'overdue' => false,
            'lines' => [self::invoiceLine('line', 1500)],
            'total' => self::money(1500),
            'tax' => self::money(0),
            'paid' => self::money(0),
            'owed' => self::money(1500),
            'payments' => [],
            'broughtByImport' => false,
            'checkoutUse' => 'singlePayments',
            'raisedByPersonId' => null,
        ], ...$fields];
    }

    /**
     * A line of an invoice.
     *
     * @param  string  $word  Its id's word.
     * @param  int  $cents  Its price, nothing paid of it.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function invoiceLine(string $word, int $cents, array $fields = []): array
    {
        return ['etag' => '"r9f8b495f7006f32e242a8f212d5b35fc"', ...[
            'id' => A::id($word),
            'type' => 'fee',
            'forId' => A::id('payer'),
            'words' => 'A replaced saw blade',
            'amount' => self::money($cents),
            'priceChanges' => [],
            'taxes' => [],
            'termStartsOn' => null,
            'termEndsOn' => null,
            'total' => self::money($cents),
            'adjusted' => self::money(0),
            'adjustments' => [],
            'paid' => self::money(0),
            'refunded' => self::money(0),
            'owed' => self::money($cents),
            'state' => 'open',
        ], ...$fields];
    }

    /**
     * A dispute.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function dispute(string $word, array $fields = []): array
    {
        return IncludedPages::fold(['etag' => '"rbc7458af17dce55814d62537dad070df"', ...[
            'id' => A::id($word),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'chargeId' => A::id('charge'),
            'paymentId' => A::id('payment'),
            'state' => 'opened',
            'recordedAt' => A::MOMENT,
            'events' => [['state' => 'opened', 'at' => A::MOMENT, 'amount' => self::money(5000)]],
            'notes' => [],
        ], ...$fields], ['notes']);
    }

    /**
     * A note an admin wrote of a dispute, as noting one answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function disputeNote(string $word, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"r3e4a9f289f17c39de1e86b816dd51643"', 'words' => 'Called the payer.', 'writtenAt' => A::MOMENT, 'writtenByPersonId' => null, 'writtenByIntegrationKey' => null, ...$fields];
    }

    /**
     * An order to pay credit out.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    public static function payoutOrder(string $word, array $fields = []): array
    {
        return ['etag' => '"r3637555f49b2a95908afd16cae6b314d"', ...[
            'id' => A::id($word),
            'payer' => A::personSummary('payer', 'Sample Payer'),
            'amount' => self::money(2000),
            'method' => 'check',
            'note' => null,
            'state' => 'waiting',
            'orderedAt' => A::MOMENT,
            'confirmedAt' => null,
            'orderedByPersonId' => null,
            'confirmedByPersonId' => null,
        ], ...$fields];
    }

    /**
     * A person's account.
     *
     * @param  int  $creditCents  What they have in credit.
     * @return array<string, mixed>
     */
    public static function account(int $creditCents = 2000): array
    {
        return [
            'personId' => A::id('payer'),
            'etag' => '"r90be13b80c63c6b283443c8aa267c3d1"',
            'billingDay' => null,
            'nextCharge' => null,
            'owed' => self::money(1500),
            'overdue' => self::money(0),
            'inCredit' => self::money($creditCents),
            'savedMethod' => null,
        ];
    }
}
