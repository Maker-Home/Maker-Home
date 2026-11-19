<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area money, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class MoneyPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'money';

    /** @var array<string, array{level: string, relationships: list<string>, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'money.plan.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.item.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.invoice.list' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.invoice.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult', 'scopeSubject'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.invoice.raise' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.invoice.adjust' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.invoice.pay' => ['level' => 'edit', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.payment.list' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.payment.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.payment.recordOutside' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.credit.payOut' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.paymentMethod.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.paymentMethod.change' => ['level' => 'none', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.charge.settleByHand' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.account.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.billing.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.billing.run' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.recovery.list' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.recovery.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult', 'scopeSubject'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.recovery.work' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.recovery.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.payment.refund' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.dispute.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.dispute.work' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.taxTable.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.taxTable.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.discountCode.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.discountCode.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.donation.list' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.donation.view' => ['level' => 'view', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.donation.stop' => ['level' => 'none', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.legacySubscription.view' => ['level' => 'view', 'relationships' => ['own', 'payer'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.legacySubscription.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.heldPayment.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.heldPayment.assign' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.outsideSale.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.reconciliation.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.reconciliation.run' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.accounting.export' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.switch.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.switch.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.timeEntry.correct' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.payArrangement.set' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.instructorPay.view' => ['level' => 'view', 'relationships' => ['own'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.instructorPay.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'money.instructorEarning.question' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
    ];
}
