<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Enums\Ledger\InvoiceLineType;
use App\Services\Payments\ChargeMatters;
use Tests\TestCase;

/**
 * Every type of invoice line is placed with the permission an admin who charges it to another person's saved
 * method is asked (PAY-19).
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
            'membershipTerm' => 'members.membership.create',
            'itemTerm' => 'members.membership.create',
            'classSeat' => 'events.registration.create',
            'materialsFee' => 'events.registration.create',
            'donation' => 'money.account.chargeDue',
            'fee' => 'money.account.chargeDue',
            'planChangeCredit' => 'members.membership.create',
            'planChangeCharge' => 'members.membership.create',
        ], $placed);
    }
}
