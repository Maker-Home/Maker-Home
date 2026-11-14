<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Support\Payments\BilledElsewhere;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\SavedMethodFollowUps;
use Tests\TestCase;

/**
 * The payments part's registries and its order (docs/design.md PAY-9, PAY-16, PAY-34, MIG-14): who bills
 * a line's thing elsewhere, by its kind, with a kind nobody registered billed here alone; what follows a
 * charge, by its origin, and what follows a method becoming the saved one, each told once and each
 * registered once; and an order that pays no line, a line twice or says nothing of what it is for is
 * refused as it is made.
 */
final class PaymentsRegistriesTest extends TestCase
{
    public function test_who_bills_a_line_elsewhere_is_answered_by_its_kind_and_a_kind_nobody_registered_is_billed_here(): void
    {
        $billed = new BilledElsewhere;
        $billed->add(InvoiceLineKind::MembershipTerm, static fn (string $forId): bool => $forId === 'elsewhere');

        $this->assertTrue($billed->bills($this->line(InvoiceLineKind::MembershipTerm, 'elsewhere')));
        $this->assertFalse($billed->bills($this->line(InvoiceLineKind::MembershipTerm, 'here')));
        $this->assertFalse($billed->bills($this->line(InvoiceLineKind::ServiceTerm, 'elsewhere')));
        $this->assertSame([InvoiceLineKind::MembershipTerm], $billed->kinds());
        $this->expectException(\LogicException::class);
        $billed->add(InvoiceLineKind::MembershipTerm, static fn (string $forId): bool => true);
    }

    public function test_a_charge_s_outcome_is_told_to_its_origin_s_follow_up_alone_and_an_origin_is_registered_once(): void
    {
        $followUps = new ChargeFollowUps;
        $told = [];
        $followUps->add(PaymentsChargeOrigin::Renewal, static function (Charge $charge) use (&$told): void {
            $told[] = $charge->state;
        });
        $renewal = new Charge(['origin' => PaymentsChargeOrigin::Renewal, 'state' => PaymentsChargeState::Failed]);
        $checkout = new Charge(['origin' => PaymentsChargeOrigin::Checkout, 'state' => PaymentsChargeState::Succeeded]);

        $followUps->tell($renewal);
        $followUps->tell($checkout);

        $this->assertSame([PaymentsChargeState::Failed], $told);
        $this->assertSame([PaymentsChargeOrigin::Renewal], $followUps->origins());
        $this->expectException(\LogicException::class);
        $followUps->add(PaymentsChargeOrigin::Renewal, static function (Charge $charge): void {});
    }

    public function test_every_follow_up_of_a_saved_method_is_told_in_the_order_registered_and_a_name_is_registered_once(): void
    {
        $followUps = new SavedMethodFollowUps;
        $told = [];
        $followUps->add('first', static function (PaymentMethod $method) use (&$told): void {
            $told[] = 'first';
        });
        $followUps->add('second', static function (PaymentMethod $method) use (&$told): void {
            $told[] = 'second';
        });

        $followUps->tell(new PaymentMethod);

        $this->assertSame(['first', 'second'], $told);
        $this->assertSame(['first', 'second'], $followUps->names());
        $this->expectException(\LogicException::class);
        $followUps->add('first', static function (PaymentMethod $method): void {});
    }

    public function test_an_order_pays_at_least_one_line_each_once_and_says_what_it_is_for(): void
    {
        $payer = new Person;
        $line = $this->line(InvoiceLineKind::Fee, 'payer', 7);
        $made = new ChargeOrder($payer, [$line], PaymentsChargeOrigin::InvoicePayment, 'A fee', true);
        $this->assertSame([$line], $made->lines);

        foreach ([[[], 'A fee', null], [[$line, $line], 'A fee', null], [[$line], ' ', null], [[$line], str_repeat('x', ChargeOrder::DESCRIPTION_MAX_LENGTH + 1), null], [[$line], 'A fee', '']] as [$lines, $description, $originKey]) {
            try {
                new ChargeOrder($payer, $lines, PaymentsChargeOrigin::InvoicePayment, $description, true, $originKey);
                $this->fail('The order was taken.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A line of an invoice, made in memory and never saved.
     *
     * @param  InvoiceLineKind  $kind  Its kind.
     * @param  string  $forId  What it is for.
     * @param  int  $key  Its row key.
     */
    private function line(InvoiceLineKind $kind, string $forId, int $key = 1): InvoiceLine
    {
        $line = new InvoiceLine(['kind' => $kind, 'for_record' => $forId]);
        $line->id = $key;

        return $line;
    }
}
