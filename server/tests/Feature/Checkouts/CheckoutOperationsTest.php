<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Models\Checkouts\Checkout;
use App\Models\Checkouts\CheckoutLine;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Services\Integrations\PluginAdministration;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Services\SignIn\ClientService;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\SignIn\FrontendReturnAddresses;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Payments\GivenPaymentPluginUses;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * The checkouts tag's operations through the whole API layer (docs/design.md PAY-1, PAY-2, PAY-4, PAY-9,
 * PAY-24, PAY-25, PAY-46, D130, SEC-10, SEC-12, SEC-62, API-4; decisions 23 and 24 of the plan): a payer
 * starts a checkout of their own invoice, completes it with the entry the plugin's fields gave and reads it
 * until it is paid, and completing twice charges once; the checkout is read, completed and tried again
 * only with its secret, its id alone being answered as none, and a wrong secret is written as a refused
 * credential and counted once, as a failure of the checkout class; an entry that holds a card's number is
 * refused before anything is recorded; a redirect's addresses must be ones a registered client holds;
 * another person's invoice is an unknown reference, and another person's record is not found; a declined
 * checkout is tried again with a fresh presentation; a method is saved, or replaced with a reauthentication,
 * through a checkout that charges nothing; the plugins on offer are listed in order; an undeclared field
 * is refused; and no answer may be stored.
 */
final class CheckoutOperationsTest extends CheckoutsTestCase
{
    use GuessesCountedOnce;

    public function test_a_payer_pays_their_own_invoice_through_a_checkout_and_completing_twice_charges_once(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [1500, 500]);

        $started = $this->start($invoice, $plugin, $as)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('checkout.state', 'open')->assertJsonPath('checkout.amount.amount', 2000)->assertJsonPath('checkout.savesMethod', false)
            ->assertJsonPath('checkout.presentation.type', 'fields')->assertJsonPath('checkout.presentation.hosts.script', [FakePaymentCompany::FIELDS_HOST])
            ->assertJsonPath('checkout.pluginId', $plugin->id->value);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');
        $this->assertGreaterThanOrEqual(22, strlen($secret), 'The secret holds at least 128 random bits.');
        $checkout = $this->checkoutOf($id);
        $this->assertNotSame($secret, $checkout->secret_fingerprint, 'Only the fingerprint of the secret is kept.');
        $this->assertSame(2, $this->stored(CheckoutLine::class)->where('checkout_id', $checkout->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged before the checkout is completed.');

        $this->complete($id, $secret)->assertStatus(202)->assertJsonPath('state', 'pending')->assertJsonPath('id', $id)->assertHeader('Cache-Control', 'no-store');
        $this->complete($id, $secret)->assertStatus(202)->assertJsonPath('state', 'pending');
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame($checkout->charge_reference, $charge->public_id, 'The charge takes the id the checkout was begun under.');
        $this->assertNull($charge->payment_method_id);
        $this->assertSame(PaymentsChargeOrigin::Checkout, $charge->origin);
        $this->assertTrue($charge->payer_present);
        $this->assertNotNull($this->checkoutOf($id)->encrypted_entry, 'The entry waits for the worker.');

        $this->work();
        $this->assertSame(1, $this->work() + 1, 'Nothing more is left to work.');
        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode($secret))->assertStatus(200)->assertJsonPath('state', 'succeeded')
            ->assertJsonPath('failureReason', null)->assertJsonPath('presentation', null)->assertHeader('Cache-Control', 'no-store');
        $paid = $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode($secret))->json('paymentId');
        $this->assertIsString($paid);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(1, count(array_filter(array_keys($this->company->charges), static fn (string $reference): bool => $reference === $charge->public_id)), 'The company took one charge.');
        $this->assertNull($this->checkoutOf($id)->encrypted_entry, 'The entry is cleared once the charge is settled.');
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($payer), 'Nothing was saved.');

        $this->complete($id, $secret)->assertStatus(202)->assertJsonPath('state', 'succeeded');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Completing again charges nothing more.');
    }

    public function test_a_checkout_is_read_completed_and_tried_again_only_with_its_secret(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $started = $this->start($this->ledgerRows->invoice($payer, [900]), $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $wrong = 'not-the-secret-'.$this->unknownId()->value;

        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.$wrong)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->complete($id, $wrong)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $wrong])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/checkouts/'.$this->unknownId()->value.'?secret='.$wrong)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/checkouts/'.$id)->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertNull($this->checkoutOf($id)->completed_at);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode((string) $started->json('secret')))->assertStatus(200)->assertJsonPath('state', 'open');
    }

    public function test_a_wrong_secret_at_completing_is_written_once_and_counted_once_as_a_failure_of_the_checkout_class(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $started = $this->start($this->ledgerRows->invoice($payer, [900]), $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $wrong = 'not-the-secret-'.$this->unknownId()->value;
        $address = $this->countGuessesOf(RateLimitClass::Checkout);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->complete($id, $wrong),
            [404, 'notFound'],
            fn (): TestResponse => $this->complete($id, (string) $started->json('secret')),
            202,
            $wrong,
            fn (): int => $this->stored(Charge::class)->where('person_id', $payer->id)->count(),
        );
    }

    public function test_an_entry_that_holds_a_card_number_is_refused_and_nothing_is_recorded(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $started = $this->start($this->ledgerRows->invoice($payer, [900]), $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');

        $this->complete($id, (string) $started->json('secret'), 'succeeded', ['note' => '4111 1111 1111 1111'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/complete', ['secret' => $started->json('secret'), 'entry' => ['a', 'b']])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $checkout = $this->checkoutOf($id);
        $this->assertNull($checkout->completed_at);
        $this->assertNull($checkout->encrypted_entry);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting());
    }

    public function test_a_redirect_comes_back_only_to_an_address_a_registered_client_holds(): void
    {
        $this->company->presents = PaymentPresentationType::Redirect;
        $plugin = $this->fakePlugin(['presents' => 'redirect', 'checkoutScript' => null, 'scriptHosts' => [], 'frameHosts' => [], 'connectHosts' => [], 'redirectHosts' => [FakePaymentCompany::PAGE_HOST]]);
        $host = 'https://checkout-'.strtolower($this->unknownId()->value).'.example.org';
        DB::transaction(fn (): mixed => $this->app->make(ClientService::class)->register('Checkout frontend', FrontendReturnAddresses::withReauthentications([$host.'/signIn/return'])));
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [700]);
        $state = 'state-'.bin2hex(random_bytes(12));

        $this->start($invoice, $plugin, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->start($invoice, $plugin, $as, ['redirect' => ['returnAddress' => $host.'/checkout/returned', 'cancelAddress' => $host.FrontendReturnAddresses::CHECKOUT_CANCEL_PATH, 'state' => $state]])
            ->assertStatus(422)->assertJsonPath('error.code', 'returnAddressRefused')->assertJsonPath('error.fields.returnAddress', 'This is not an address a registered client holds.');
        $this->assertSame(0, $this->stored(Checkout::class)->where('person_id', $payer->id)->count());

        $this->start($invoice, $plugin, $as, ['redirect' => ['returnAddress' => $host.FrontendReturnAddresses::CHECKOUT_RETURN_PATH, 'cancelAddress' => $host.FrontendReturnAddresses::CHECKOUT_CANCEL_PATH, 'state' => $state]])
            ->assertStatus(201)->assertJsonPath('checkout.presentation.type', 'redirect')->assertJsonPath('checkout.presentation.scripts', []);
        $this->assertSame($state, $this->stored(Checkout::class)->where('person_id', $payer->id)->sole()->return_state);
    }

    public function test_a_checkout_of_fields_is_given_the_way_back_where_the_client_gives_it_and_starts_without_it(): void
    {
        $plugin = $this->fakePlugin();
        $host = 'https://checkout-'.strtolower($this->unknownId()->value).'.example.org';
        DB::transaction(fn (): mixed => $this->app->make(ClientService::class)->register('Checkout frontend', FrontendReturnAddresses::withReauthentications([$host.'/signIn/return'])));
        [$payer, $as] = $this->signedIn();
        $state = 'state-'.bin2hex(random_bytes(12));
        $wayBack = ['returnAddress' => $host.FrontendReturnAddresses::CHECKOUT_RETURN_PATH, 'cancelAddress' => $host.FrontendReturnAddresses::CHECKOUT_CANCEL_PATH, 'state' => $state];

        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as, ['redirect' => [...$wayBack, 'returnAddress' => $host.'/checkout/returned']])
            ->assertStatus(422)->assertJsonPath('error.code', 'returnAddressRefused');
        $this->assertSame(0, $this->stored(Checkout::class)->where('person_id', $payer->id)->count(), 'A frontend that has not registered its way back has its checkout of fields refused too.');

        $given = $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as, ['redirect' => $wayBack])->assertStatus(201)->assertJsonPath('checkout.presentation.type', 'fields');
        $checkout = $this->checkoutOf((string) $given->json('checkout.id'));
        $asked = $this->company->checkouts[$checkout->charge_reference] ?? null;
        $this->assertNotNull($asked);
        $this->assertSame([$wayBack['returnAddress'], $wayBack['cancelAddress'], $state], [$asked->returnAddress, $asked->cancelAddress, $asked->state], 'The plugin is given the way back.');
        $this->assertSame($state, $checkout->return_state);

        $none = $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as)->assertStatus(201)->assertJsonPath('checkout.presentation.type', 'fields');
        $unasked = $this->company->checkouts[$this->checkoutOf((string) $none->json('checkout.id'))->charge_reference] ?? null;
        $this->assertNotNull($unasked);
        $this->assertFalse($unasked->givesReturn(), 'A client that gives no way back still starts a checkout of fields, as before.');
    }

    public function test_a_presentation_names_the_attribute_its_plugin_reads_the_nonce_from_and_none_where_it_names_none(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();

        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as)->assertStatus(201)->assertJsonPath('checkout.presentation.nonceAttribute', null);

        $this->company->nonceAttribute = 'data-csp-nonce';
        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $as)->assertStatus(201)->assertJsonPath('checkout.presentation.nonceAttribute', 'data-csp-nonce');
    }

    public function test_another_persons_invoice_is_an_unknown_reference_and_an_undeclared_field_is_refused(): void
    {
        $plugin = $this->fakePlugin();
        $owner = $this->people->person();
        $invoice = $this->ledgerRows->invoice($owner, [800]);
        [$other, $as] = $this->signedIn();

        $this->start($invoice, $plugin, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/checkouts', ['invoiceIds' => [$this->unknownId()->value], 'pluginId' => $plugin->id->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->start($this->ledgerRows->invoice($other, [800]), $plugin, $as, ['amount' => 1])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$owner->public_id.'/paymentMethods/save', ['pluginId' => $plugin->id->value], $as)->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$owner->public_id.'/paymentMethods/replace', ['pluginId' => $plugin->id->value], $as)->assertStatus(404);

        $this->assertSame(0, $this->stored(Checkout::class)->whereIn('person_id', [$owner->id, $other->id])->count());
    }

    public function test_a_checkout_without_an_idempotency_key_is_refused(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->freshKeyForEachWrite = false;

        $this->start($this->ledgerRows->invoice($payer, [800]), $plugin, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame(0, $this->stored(Checkout::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_declined_checkout_is_tried_again_with_a_fresh_presentation(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [1200]);
        $started = $this->start($invoice, $plugin, $as)->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');
        $first = $this->checkoutOf($id)->charge_reference;

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret])->assertStatus(409)->assertJsonPath('error.code', 'notFailed');
        $this->complete($id, $secret, 'payerMustAct')->assertStatus(202);
        $this->work();
        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode($secret))->assertJsonPath('state', 'failed')->assertJsonPath('failureReason', 'payerMustAct');

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret])->assertStatus(200)->assertJsonPath('state', 'open')->assertJsonPath('presentation.type', 'fields');
        $this->assertNotSame($first, $this->checkoutOf($id)->charge_reference, 'It is begun again under a new reference.');
        $this->complete($id, $secret)->assertStatus(202);
        $this->work();

        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode($secret))->assertJsonPath('state', 'succeeded');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_checkout_that_saves_a_method_not_yet_settled_refuses_disable_until_it_is_settled(): void
    {
        $plugin = $this->fakePlugin();
        [$person, $as] = $this->signedIn();
        $started = $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/paymentMethods/save', ['pluginId' => $plugin->id->value], $as)->assertStatus(201);
        $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'))->assertStatus(202);
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        $disable = fn (): InstalledPlugin|Refusal => $this->actors->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->installed($plugin->name()), PluginState::Off)));

        $refused = $disable();
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame("The {$plugin->name()} plugin cannot be disabled yet: It has 1 checkouts that save a payment method not yet settled; disable it once they are settled.", $refused->message);

        $this->work();
        $saved = $this->app->make(PaymentMethods::class)->savedFor($person);
        $this->assertInstanceOf(PaymentMethod::class, $saved);
        DB::transaction(function () use ($saved): void {
            $this->app->make(PaymentMethods::class)->end($saved, PaymentsMethodEnd::Removed);
        });
        $this->assertInstanceOf(InstalledPlugin::class, $disable(), 'Once settled, and its method ended, nothing depends on it.');
    }

    public function test_a_method_is_saved_through_a_checkout_that_charges_nothing_and_replaced_with_a_reauthentication(): void
    {
        $plugin = $this->fakePlugin();
        [$person, $as] = $this->signedIn();

        $started = $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/paymentMethods/save', ['pluginId' => $plugin->id->value], $as)->assertStatus(201)
            ->assertJsonPath('checkout.amount.amount', 0)->assertJsonPath('checkout.savesMethod', true)->assertJsonPath('checkout.purpose', 'savedMethod');
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');
        $this->complete($id, $secret)->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $person->id)->count(), 'A checkout that charges nothing has no charge.');
        $this->work();

        $this->callOperation('GET', '/api/v1/checkouts/'.$id.'?secret='.urlencode($secret))->assertJsonPath('state', 'succeeded');
        $saved = $this->app->make(PaymentMethods::class)->savedFor($person);
        $this->assertInstanceOf(PaymentMethod::class, $saved);
        $this->assertNull($this->checkoutOf($id)->encrypted_entry);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/paymentMethods/save', ['pluginId' => $plugin->id->value], $as)->assertStatus(409)->assertJsonPath('error.code', 'methodAlreadySaved');

        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/paymentMethods/replace', ['pluginId' => $plugin->id->value], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $replacing = $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/paymentMethods/replace', ['pluginId' => $plugin->id->value], $as)->assertStatus(201);
        $this->complete((string) $replacing->json('checkout.id'), (string) $replacing->json('secret'))->assertStatus(202);
        $this->work();

        $now = $this->app->make(PaymentMethods::class)->savedFor($person);
        $this->assertInstanceOf(PaymentMethod::class, $now);
        $this->assertNotSame($saved->id, $now->id, 'The new method replaces the old one in one step.');
        $this->assertNotNull($this->stored(PaymentMethod::class)->whereKey($saved->id)->sole()->ended_at);
    }

    public function test_a_payer_with_a_saved_method_is_refused_saving_another_at_a_checkout(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);

        $this->start($this->ledgerRows->invoice($payer, [600]), $plugin, $as, ['saveMethod' => true])->assertStatus(409)->assertJsonPath('error.code', 'methodAlreadySaved');
    }

    public function test_the_plugins_a_column_offers_are_listed_in_its_order_and_a_checkout_script_is_read(): void
    {
        $fake = $this->fakePlugin();
        $sample = $this->samplePlugin();
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [], 'singlePayments' => [$sample->id->value, $this->unknownId()->value, $fake->id->value], 'adminCharges' => []]);

        $listed = $this->callOperation('GET', '/api/v1/paymentPlugins?use=singlePayments')->assertStatus(200)->json('items');
        $this->assertIsArray($listed);
        $this->assertSame([$sample->id->value, $fake->id->value], array_column($listed, 'id'), 'The plugins the column names, in its order, an id of no plugin passed over.');
        $this->assertSame([], $this->callOperation('GET', '/api/v1/paymentPlugins?use=recurringCharges')->assertStatus(200)->json('items'), 'An empty column offers none.');
        $this->callOperation('GET', '/api/v1/paymentPlugins')->assertStatus(400);

        $script = $this->callOperation('GET', '/api/v1/paymentPlugins/'.$sample->id->value.'/checkoutScript')->assertStatus(200);
        $text = (string) file_get_contents(base_path('tests/Support/Integrations/DevelopmentPlugins/SamplePayments/checkout.js'));
        $script->assertJsonPath('text', $text)->assertJsonPath('integrity', 'sha384-'.base64_encode(hash('sha384', $text, true)));
        $this->callOperation('GET', '/api/v1/paymentPlugins/'.$this->unknownId()->value.'/checkoutScript')->assertStatus(404);
    }

    public function test_an_admin_pays_an_invoice_for_its_payer_and_is_named_on_the_charge(): void
    {
        $plugin = $this->fakePlugin();
        [$admin, $as] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [800]);

        $started = $this->start($invoice, $plugin, $as)->assertStatus(201);
        $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'))->assertStatus(202);

        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame($admin->id, $charge->ordered_by_person_id);
    }
}
