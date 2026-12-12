<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\CheckoutGuard\CountingCheckoutGuard;
use App\Services\Checkouts\CheckoutOutcomes;
use Database\Fixtures\CheckoutFixture;
use Illuminate\Support\Facades\DB;

/**
 * Where checkouts meet the checkout guard (docs/design.md SEC-12): a signed-in payer paying their own
 * invoice is counted as that payer alone, and refused once their own declines reach the number for one
 * source, while every other payer and the address the declines came from still start; and an outcome is
 * noted under its charge's id, so a decline noted twice for one charge is counted once.
 */
final class CheckoutGuardJoinTest extends CheckoutsTestCase
{
    public function test_a_signed_in_payer_at_their_own_number_is_refused_and_nobody_else_is(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        [$other, $otherAs] = $this->signedIn();
        $this->assertInstanceOf(Person::class, $payer);
        $this->assertInstanceOf(Person::class, $other);
        // The default number of declines for one source is five.
        for ($i = 0; $i < 5; $i++) {
            $declined = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [700]), $plugin);
            $this->checkouts->completed($declined, $this->entryOf($declined->view->checkout->public_id, 'payerMustAct'));
            $this->work();
        }
        $this->assertSame(5, $this->payerDeclines($payer));

        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->start($this->ledgerRows->invoice($other, [700]), $plugin, $otherAs)->assertStatus(201);
        $this->assertTrue($this->app->make(CheckoutGuard::class)->checkStart(new CheckoutAttempt(CheckoutFixture::ADDRESS), null), 'The address the payer\'s declines came from is not held by them.');
    }

    public function test_a_decline_noted_twice_for_one_charge_is_counted_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $declined = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [700]), $plugin);
        $this->checkouts->completed($declined, $this->entryOf($declined->view->checkout->public_id, 'payerMustAct'));
        $this->work();
        $this->assertSame(1, $this->payerDeclines($payer));
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($declined->view->checkout->public_id)->charge_reference)->sole();
        $this->assertInstanceOf(Charge::class, $charge);

        DB::transaction(function () use ($charge): void {
            $this->app->make(CheckoutOutcomes::class)->charged($charge);
        });

        $this->assertSame(1, $this->payerDeclines($payer), 'The same charge\'s decline, noted again as a job tried again notes it, counts nothing more.');
    }

    /**
     * The declines counted against a signed-in payer, in every minute.
     *
     * @param  Person  $payer  The payer.
     */
    private function payerDeclines(Person $payer): int
    {
        $source = $this->app->make(CountingCheckoutGuard::class)->sources(new CheckoutAttempt(CheckoutFixture::ADDRESS, payerPersonId: $payer->public_id), null)[0];

        return (int) DB::table('checkout_attempt_counts')->where('source_type', $source->type->value)->where('source_key', $source->key)->sum('declines');
    }
}
