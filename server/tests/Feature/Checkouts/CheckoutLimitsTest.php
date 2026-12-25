<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Payments\Charge;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What holds a checkout begun: the time the payment company gave it, the cards one source may try, and an invoice whose
 * payer changed (PAY-2, SEC-12, MEM-2).
 */
final class CheckoutLimitsTest extends CheckoutsTestCase
{
    public function test_a_completion_a_second_late_is_refused_and_the_checkout_reads_expired(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $expiresAt = CarbonImmutable::now()->addMinutes(10)->startOfSecond();
        $this->provider->checkoutsExpireAt = $expiresAt;
        $started = $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');

        $this->travelTo($expiresAt->addSecond());

        $this->complete($id, $secret)->assertStatus(409)->assertJsonPath('error.code', 'checkoutExpired')
            ->assertJsonPath('error.message', 'This payment was begun too long ago and has expired. Start it again.');
        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode($secret))->assertStatus(200)->assertJsonPath('state', 'expired');
        $this->work();
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged.');
    }

    public function test_a_retry_takes_the_new_time_and_is_refused_past_it(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $expiresAt = CarbonImmutable::now()->addMinutes(10)->startOfSecond();
        $this->provider->checkoutsExpireAt = $expiresAt;
        $started = $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');
        $this->complete($id, $secret, 'payerMustAct')->assertStatus(202);
        $this->work();
        $this->provider->checkoutsExpireAt = $expiresAt->addHour();

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret])->assertStatus(200);
        $kept = $this->checkoutOf($id)->expires_at;
        $this->assertNotNull($kept);
        $this->assertTrue($expiresAt->addHour()->equalTo($kept), 'A retry takes the time the payment company gives the new beginning.');
        $this->travelTo($expiresAt->addSecond());
        $this->complete($id, $secret, 'payerMustAct')->assertStatus(202);
        $this->work();

        $this->travelTo($expiresAt->addHour()->addSecond());
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret])->assertStatus(409)->assertJsonPath('error.code', 'checkoutExpired');
    }

    public function test_the_sixth_completion_after_five_declines_is_refused_over_limit(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        // Six begun in a row, before any is completed, so every start passes the guard.
        $begun = [];
        for ($i = 0; $i < 6; $i++) {
            $begun[] = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [700]), $plugin);
        }
        // The default number of declines for one source is five.
        foreach (array_slice($begun, 0, 5) as $declined) {
            $this->checkouts->completed($declined, $this->entryOf($declined->view->checkout->public_id, 'payerMustAct'));
            $this->work();
        }
        $this->assertSame(5, $this->stored(Charge::class)->where('person_id', $payer->id)->count());

        $sixth = $begun[5];
        $this->complete($sixth->view->checkout->public_id, $sixth->secret, 'payerMustAct')->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->work();
        $this->assertSame(5, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'No sixth card is tried.');
        $this->assertNull($this->checkoutOf($sixth->view->checkout->public_id)->completed_at);
    }

    public function test_a_completion_after_the_household_s_payer_changed_is_answered_as_not_found(): void
    {
        $plugin = $this->fakePlugin();
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        [, $as] = $this->signedIn(person: $former);
        $invoice = $this->ledgerRows->invoice($former, [2500], InvoiceLineType::MembershipTerm, forId: $family['membership']->public_id);
        $started = $this->start($invoice, $plugin, $as)->assertStatus(201);
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(HouseholdRepository::class)->changePayer($family['household'], $new)));

        $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'))->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->work();
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$former->id, $new->id])->count());
    }
}
