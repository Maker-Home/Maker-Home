<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentPluginUse;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What a checkout offers, by the matrix of the payment settings (docs/design.md PAY-4, ADM-18): each
 * customer column keeps its order, a plugin it does not name is not offered and an empty one offers none;
 * the column a checkout asks follows what it pays and who pays it, an admin's person and an integration key
 * the admin's column, the payer, a personal token of theirs among them, a customer's; each start and a retry
 * are refused at a plugin with no yes, in the customer's words or the admin's, and while nothing is
 * offered a customer is told online payment is not set up; a checkout records the column it asked, which a
 * retry asks again, an admin's and a key's alike; and a checkout begun completes after its yes is taken away. Money moves, so each rule has its test.
 */
final class CheckoutPluginUsesTest extends CheckoutsTestCase
{
    /** The customer's words of a plugin not offered. */
    private const string CUSTOMER_WORDS = 'This way to pay is not offered for this. Choose another.';

    /** The customer's words while neither customer column offers a plugin. */
    private const string NOT_SET_UP_WORDS = 'Online payment isn\'t set up yet.';

    public function test_each_customer_column_keeps_its_order_offers_only_what_it_names_and_an_empty_one_offers_none(): void
    {
        [$first, $second, $unnamed] = [$this->fakePlugin(), $this->fakePlugin(), $this->fakePlugin()];
        $this->matrix([$second, $first], [$first, $second], []);

        foreach (['recurringCharges' => [$second, $first], 'singlePayments' => [$first, $second], 'adminCharges' => []] as $use => $expected) {
            $listed = $this->callOperation('GET', '/api/v1/paymentPlugins?use='.$use)->assertStatus(200)->json('items');
            $this->assertIsArray($listed);
            $this->assertSame(array_map(static fn (InstalledPlugin $plugin): string => $plugin->id->value, $expected), array_column($listed, 'id'), "The column {$use}, in its order.");
            $this->assertNotContains($unnamed->id->value, array_column($listed, 'id'));
        }
        $this->matrix([], [], []);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/paymentPlugins?use=singlePayments')->assertStatus(200)->json('items'), 'An empty column offers none.');
        $this->callOperation('GET', '/api/v1/paymentPlugins?use=everything')->assertStatus(400);
    }

    public function test_a_checkout_asks_the_recurring_column_for_a_term_or_a_saving_and_the_single_one_otherwise(): void
    {
        [$recurring, $single] = [$this->fakePlugin(), $this->fakePlugin()];
        $this->matrix([$recurring], [$single], []);
        [$payer, $as] = $this->signedIn();

        $this->start($this->ledgerRows->invoice($payer, [600]), $recurring, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', self::CUSTOMER_WORDS);
        $this->start($this->ledgerRows->invoice($payer, [600]), $single, $as)->assertStatus(201);
        $this->start($this->termInvoice($payer, false), $single, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->start($this->termInvoice($payer, false), $recurring, $as)->assertStatus(201);
        $this->start($this->termInvoice($payer, true), $single, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->start($this->termInvoice($payer, true), $recurring, $as)->assertStatus(201);
        $this->start($this->ledgerRows->invoice($payer, [600]), $single, $as, ['saveMethod' => true])->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->start($this->ledgerRows->invoice($payer, [600]), $recurring, $as, ['saveMethod' => true])->assertStatus(201);
    }

    public function test_an_invoice_says_which_column_its_checkout_asks(): void
    {
        [$payer, $as] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/invoices/'.$this->ledgerRows->invoice($payer, [600])->public_id, headers: $as)->assertStatus(200)->assertJsonPath('checkoutUse', 'singlePayments');
        $this->callOperation('GET', '/api/v1/invoices/'.$this->termInvoice($payer, false)->public_id, headers: $as)->assertStatus(200)->assertJsonPath('checkoutUse', 'recurringCharges');
        $this->callOperation('GET', '/api/v1/invoices/'.$this->termInvoice($payer, true)->public_id, headers: $as)->assertStatus(200)->assertJsonPath('checkoutUse', 'recurringCharges');
    }

    public function test_an_admin_and_a_key_ask_the_admin_column_in_the_admin_s_words_and_the_payer_s_token_a_customer_s(): void
    {
        $plugin = $this->fakePlugin();
        $this->matrix([$plugin], [$plugin], []);
        [, $admin] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));
        $payer = $this->people->person();
        $adminWords = "You can't take a payment at {$plugin->name()} for someone else. Allow it in Payment settings first.";

        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $admin)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', $adminWords);
        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $key)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', $adminWords);
        $this->assertSame(0, $this->stored(Checkout::class)->where('person_id', $payer->id)->count());

        [$owner, $token] = $this->signedInWithPersonalToken();
        $this->start($this->ledgerRows->invoice($owner, [700]), $plugin, $token)->assertStatus(201);

        $this->matrix([], [], [$plugin]);
        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $admin)->assertStatus(201);
        $this->start($this->ledgerRows->invoice($payer, [700]), $plugin, $key)->assertStatus(201);
        $this->start($this->ledgerRows->invoice($owner, [700]), $plugin, $token)->assertStatus(422)->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
    }

    public function test_while_the_matrix_is_empty_a_customer_is_told_online_payment_is_not_set_up_and_an_admin_to_allow_a_plugin(): void
    {
        $plugin = $this->fakePlugin();
        $this->matrix([], [], []);
        [$payer, $as] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $invoice = $this->ledgerRows->invoice($payer, [600]);
        $unknown = ['invoiceIds' => [$invoice->public_id], 'pluginId' => $this->unknownId()->value];

        $this->start($invoice, $plugin, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
        $this->callOperationFromRead('POST', '/api/v1/checkouts', $unknown, $as)->assertStatus(422)->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
        $this->start($invoice, $plugin, $admin)->assertStatus(422)->assertJsonPath('error.message', "You can't take a payment at {$plugin->name()} for someone else. Allow it in Payment settings first.");
        $this->callOperationFromRead('POST', '/api/v1/checkouts', $unknown, $admin)->assertStatus(422)
            ->assertJsonPath('error.message', "You can't take a payment for someone else yet. Allow a payment plugin for it in Payment settings first.");
    }

    public function test_a_customer_is_told_online_payment_is_not_set_up_where_the_column_their_checkout_asks_is_empty_whatever_the_other_holds(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();

        $this->matrix([], [$plugin], []);
        $this->start($this->termInvoice($payer, false), $plugin, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
        $this->start($this->ledgerRows->invoice($payer, [600]), $plugin, $as)->assertStatus(201);

        $this->matrix([$plugin], [], []);
        $this->start($this->ledgerRows->invoice($payer, [600]), $plugin, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
        $this->start($this->termInvoice($payer, false), $plugin, $as)->assertStatus(201);
    }

    public function test_saving_and_replacing_a_method_ask_the_recurring_column(): void
    {
        $plugin = $this->fakePlugin();
        $this->matrix([], [$plugin], [$plugin]);
        [$person, $as] = $this->signedIn();
        $save = '/api/v1/people/'.$person->public_id.'/paymentMethods/save';
        $replace = '/api/v1/people/'.$person->public_id.'/paymentMethods/replace';

        $this->callOperationFromRead('POST', $save, ['pluginId' => $plugin->id->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
        $this->savedFake($person, $plugin);
        $this->callOperationFromRead('POST', $replace, ['pluginId' => $plugin->id->value], $as)->assertStatus(422)->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);

        $this->matrix([$plugin], [], []);
        $this->callOperationFromRead('POST', $replace, ['pluginId' => $plugin->id->value], $as)->assertStatus(201);
    }

    public function test_a_retry_asks_the_settings_again_and_a_checkout_begun_completes_after_its_yes_is_taken_away(): void
    {
        $plugin = $this->fakePlugin();
        $this->matrix([], [$plugin], []);
        [$payer, $as] = $this->signedIn();
        $declined = $this->start($this->ledgerRows->invoice($payer, [900]), $plugin, $as)->assertStatus(201);
        $begun = $this->start($this->ledgerRows->invoice($payer, [400]), $plugin, $as)->assertStatus(201);
        $this->complete((string) $declined->json('checkout.id'), (string) $declined->json('secret'), 'payerMustAct')->assertStatus(202);
        $this->work();

        $this->matrix([], [], []);
        $retry = ['secret' => (string) $declined->json('secret')];
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$declined->json('checkout.id').'/retry', $retry)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', self::NOT_SET_UP_WORDS);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        $this->work();
        $this->callOperation('GET', '/api/v1/checkouts/'.$begun->json('checkout.id').'?secret='.urlencode((string) $begun->json('secret')))->assertJsonPath('state', 'succeeded');

        $this->matrix([], [$plugin], []);
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$declined->json('checkout.id').'/retry', $retry)->assertStatus(200)->assertJsonPath('state', 'open');
    }

    public function test_an_admin_s_retry_and_a_key_s_ask_the_admin_column_again(): void
    {
        $plugin = $this->fakePlugin();
        [, $admin] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));

        foreach (['an admin' => $admin, 'a key' => $key] as $who => $as) {
            $this->matrix([], [], [$plugin]);
            $started = $this->start($this->ledgerRows->invoice($this->people->person(), [900]), $plugin, $as)->assertStatus(201);
            $this->assertSame(PaymentPluginUse::AdminCharges, $this->checkoutOf((string) $started->json('checkout.id'))->plugin_use, "The checkout {$who} began records the admin column.");
            $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'), 'payerMustAct')->assertStatus(202);
            $this->work();
            $retry = ['secret' => (string) $started->json('secret')];

            $this->matrix([$plugin], [$plugin], []);
            $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$started->json('checkout.id').'/retry', $retry)->assertStatus(422)
                ->assertJsonPath('error.message', "You can't take a payment at {$plugin->name()} for someone else. Allow it in Payment settings first.");
            $this->matrix([], [], [$plugin]);
            $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$started->json('checkout.id').'/retry', $retry)->assertStatus(200)->assertJsonPath('state', 'open');
        }
    }

    /**
     * Give the matrix, each column in its order.
     *
     * @param  list<InstalledPlugin>  $recurring  The recurring column.
     * @param  list<InstalledPlugin>  $single  The single payments column.
     * @param  list<InstalledPlugin>  $admin  The admin's column.
     */
    private function matrix(array $recurring, array $single, array $admin): void
    {
        $ids = static fn (array $plugins): array => array_map(static fn (InstalledPlugin $plugin): string => $plugin->id->value, $plugins);
        $this->settings->set(PaymentsSettings::PLUGIN_USES, [
            PaymentPluginUse::RecurringCharges->value => $ids($recurring),
            PaymentPluginUse::SinglePayments->value => $ids($single),
            PaymentPluginUse::AdminCharges->value => $ids($admin),
        ]);
    }

    /**
     * An invoice of a recurring donation's term, with a single payment beside it where asked.
     *
     * @param  Person  $payer  Who pays it.
     * @param  bool  $withSingle  Whether a single payment is beside the term.
     */
    private function termInvoice(Person $payer, bool $withSingle): Invoice
    {
        $term = new PricedLine(new DueItem(InvoiceLineType::Donation, $payer->public_id, 'A month of a donation', $this->ledgerRows->money(900), new LineTerm($this->ledgerRows->day(0), $this->ledgerRows->day(29))));
        $lines = $withSingle ? [$term, new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A fee', $this->ledgerRows->money(300)))] : [$term];
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, $lines, $this->ledgerRows->day(0), reason: 'A sample invoice.'));
        $this->assertNotInstanceOf(Refusal::class, $invoice);

        return $invoice;
    }
}
