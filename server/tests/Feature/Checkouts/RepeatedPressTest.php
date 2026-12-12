<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A payer's second press under another idempotency key (docs/design.md PAY-2, PAY-24, API-4): a browser
 * that never got the first answer, or a page drawn again with a fresh key, sends the same act again under
 * a key the server has not seen, so the server holds what is paid to one charge by itself. A checkout
 * completed again answers as it stands; a retry sent again is refused, its checkout open already; and a
 * pay link pressed again begins a second checkout of the same invoice, whose completion is refused while
 * the first's charge is under way and once the invoice owes nothing. The company is charged once.
 */
final class RepeatedPressTest extends CheckoutsTestCase
{
    public function test_a_completion_sent_again_under_another_key_charges_once(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [2400]);
        $started = $this->start($invoice, $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');

        $this->complete($id, $secret, 'succeeded', [], ['Idempotency-Key' => 'first-press-key-0001'])->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->complete($id, $secret, 'succeeded', [], ['Idempotency-Key' => 'second-press-key-0002'])->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->assertSame(1, $this->chargesOf($payer), 'The second press orders no second charge.');
        $this->work();
        $this->complete($id, $secret, 'succeeded', [], ['Idempotency-Key' => 'third-press-key-00003'])->assertStatus(202)->assertJsonPath('state', 'succeeded');

        $this->assertSame(1, $this->chargesOf($payer));
        $this->assertSame(1, $this->countProviderCharges($this->checkoutOf($id)->charge_reference), 'The company took one charge.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_retry_sent_again_under_another_key_begins_it_once_and_charges_once(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        $started = $this->start($invoice, $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');
        $this->complete($id, $secret, 'tryAgainLater', [], ['Idempotency-Key' => 'declined-press-key-01'])->assertStatus(202);
        $this->work();

        $this->retryUnder($id, $secret, 'first-retry-key-00001')->assertStatus(200)->assertJsonPath('state', 'open');
        $begun = $this->checkoutOf($id)->charge_reference;
        $this->retryUnder($id, $secret, 'second-retry-key-0002')->assertStatus(409)->assertJsonPath('error.code', 'notFailed');
        $this->assertSame($begun, $this->checkoutOf($id)->charge_reference, 'The second retry begins nothing again.');
        $this->complete($id, $secret, 'succeeded', [], ['Idempotency-Key' => 'paying-press-key-0001'])->assertStatus(202);
        $this->complete($id, $secret, 'succeeded', [], ['Idempotency-Key' => 'paying-press-key-0002'])->assertStatus(202);
        $this->work();

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->where('state', PaymentsChargeState::Succeeded->value)->count());
        $this->assertSame(2, $this->chargesOf($payer), 'The declined charge and the one that paid.');
        $this->assertSame(1, $this->countProviderCharges($begun));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_pay_link_pressed_again_under_another_key_charges_its_invoice_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin, 'tryAgainLater');
        $invoice = $this->ledgerRows->invoice($payer, [2100], InvoiceLineType::ItemTerm, forId: $this->unknownId()->value);
        $failed = $this->payments->charge($invoice);
        $this->work();
        $token = $this->linkToken($this->openCase($invoice, $failed->refresh()));
        $before = $this->chargesOf($payer);

        $first = $this->start($invoice, $plugin, [...$token, 'Idempotency-Key' => 'first-link-press-0001'], ['saveMethod' => true])->assertStatus(201);
        $second = $this->start($invoice, $plugin, [...$token, 'Idempotency-Key' => 'second-link-press-002'], ['saveMethod' => true])->assertStatus(201);
        $firstId = (string) $first->json('checkout.id');
        $secondId = (string) $second->json('checkout.id');
        $this->assertNotSame($firstId, $secondId, 'The second press begins a second checkout, which charges nothing by itself.');
        $this->complete($secondId, (string) $second->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'second-checkout-key-1'])->assertStatus(202);
        $this->complete($firstId, (string) $first->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'first-checkout-key-01'])->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $this->work();
        $this->complete($firstId, (string) $first->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'first-checkout-key-02'])->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');

        $this->assertSame($before + 1, $this->chargesOf($payer), 'One charge more than the one that failed.');
        $this->assertSame(1, $this->countProviderCharges($this->checkoutOf($secondId)->charge_reference));
        $this->assertSame(0, $this->countProviderCharges($this->checkoutOf($firstId)->charge_reference));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    /**
     * Try a checkout again through the operation under a key of the test's choosing.
     *
     * @param  string  $checkoutId  The checkout's id.
     * @param  string  $secret  Its secret.
     * @param  string  $key  The idempotency key the press is sent under.
     * @return TestResponse<Response>
     */
    private function retryUnder(string $checkoutId, string $secret, string $key): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/retry', ['secret' => $secret], ['Idempotency-Key' => $key]);
    }

    /**
     * How many charges a payer has.
     *
     * @param  Person  $payer  The payer.
     */
    private function chargesOf(Person $payer): int
    {
        return $this->stored(Charge::class)->where('person_id', $payer->id)->count();
    }

    /**
     * How many times the fake company took money under one reference.
     *
     * @param  string  $reference  The reference.
     */
    private function countProviderCharges(string $reference): int
    {
        return $this->provider->taken[$reference] ?? 0;
    }
}
