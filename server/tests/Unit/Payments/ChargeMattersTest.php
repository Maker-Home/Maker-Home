<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Enums\Ledger\InvoiceLineType;
use App\Services\Payments\ChargeMatters;
use Tests\TestCase;

/**
 * Every type of invoice line belongs to one matter, whose permission an admin who raises or charges it for
 * another person is asked (docs/design.md D268, PAY-19): a membership's, a service's, a change of plan's,
 * a donation's and a general fee's the permission that assigns a membership; a class's seat, its materials
 * and a fee for not coming the permission that registers a person for an event.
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
            'serviceTerm' => 'members.membership.assign',
            'classSeat' => 'events.registration.manage',
            'materialsFee' => 'events.registration.manage',
            'noShowFee' => 'events.registration.manage',
            'donation' => 'members.membership.assign',
            'fee' => 'members.membership.assign',
            'planChangeCredit' => 'members.membership.assign',
            'planChangeCharge' => 'members.membership.assign',
        ], $placed);
    }
}
