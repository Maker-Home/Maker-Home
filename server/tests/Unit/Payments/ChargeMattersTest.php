<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Enums\Ledger\InvoiceLineType;
use App\Services\Payments\ChargeMatters;
use Tests\TestCase;

/**
 * Every type of invoice line is placed with the permission an admin who charges it to another person's
 * saved method is asked (docs/design.md PAY-19): a membership's, a service's and a change of plan's the
 * permission that assigns a membership; a class's seat, its materials and a fee for not coming the
 * permission that registers a person for an event; a donation and a general fee, which belong to no
 * matter, the treasurer's permission that bills an account now.
 */
final class ChargeMattersTest extends TestCase
{
    public function test_every_type_of_line_is_placed_with_its_matter(): void
    {
        $placed = [];
        foreach (InvoiceLineType::cases() as $type) {
            $placed[$type->value] = ChargeMatters::permissionOf($type)->value;
        }

        $this->assertSame([
            'membershipTerm' => 'members.membership.assign',
            'itemTerm' => 'members.membership.assign',
            'classSeat' => 'events.registration.manage',
            'materialsFee' => 'events.registration.manage',
            'noShowFee' => 'events.registration.manage',
            'donation' => 'money.billing.run',
            'fee' => 'money.billing.run',
            'planChangeCredit' => 'members.membership.assign',
            'planChangeCharge' => 'members.membership.assign',
        ], $placed);
    }
}
