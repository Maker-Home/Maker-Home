<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key pays an invoice with its payer's saved method (docs/design.md PAY-16, PAY-19, API-22,
 * AUD-1): a key given the permission to pay invoices is never the payer present, so it charges any payer's
 * saved method, its maker's included, as an admin charges another person's, asked the same permission for
 * every record and the permission of each line's matter. It makes exactly one charge for one press, ordered
 * by the key and no person, with the key as the charge's audit actor, and the key is given only to a reader
 * who may see integration keys. Refused for want of either permission, nothing is charged and nothing more is
 * owed. A person's payment is unchanged, and so is one by a personal token and one by the frontend's key
 * beside a person's token, each recording the person. Until the migration that keeps the key has run, a key
 * is refused and a person's payment is taken. Money moves, so each protection has its test.
 */
final class KeyPayInvoiceTest extends PaymentsTestCase
{
    use GuardedWrites;

    /** What a key that charges an invoice of a general fee for its payer is given. */
    private const array PAYS = [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_charges_a_payers_saved_method_once_and_the_charge_is_ordered_by_the_key(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        $payer = $this->payerOwing($plugin, 1500);
        $made = KeysAlone::make($this->app, $this->people, [...self::PAYS, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $first = $this->pay($payer['invoice'], $headers, 1500)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('charge.amount.amount', 1500)->assertJsonPath('charge.payer.id', $payer['person']->public_id)->assertJsonPath('charge.orderedByIntegrationKeyId', $made->key->public_id);
        $this->assertSame($first->json(), $this->pay($payer['invoice'], $headers, 1500)->assertStatus(202)->json(), 'The repeat answers the first.');
        $this->pay($payer['invoice'], KeysAlone::headers($made), 1500)->assertStatus(202)->assertJsonPath('charge.id', $first->json('charge.id'));

        $charge = $this->stored(Charge::class)->where('person_id', $payer['person']->id)->sole();
        $this->assertSame([null, $made->key->id, false], [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id, $charge->payer_present]);
        KeyActorChecks::assertActorIsTheKey($this, $charge->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'charges', $charge->id, 'ordered', $this->people->person()->id);
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer['person']->id)->count(), 'One charge.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($payer['invoice'])->owed(), 'Paid once.');
        [, $unseeing] = $this->signedIn([Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $unseeing)->assertStatus(200)->assertJsonMissingPath('orderedByIntegrationKeyId');
    }

    public function test_a_key_charges_its_makers_own_invoice_for_them_as_one_charge_ordered_by_the_key(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);
        $maker = $this->makerOf($made);
        $this->savedFake($maker, $plugin);
        $invoice = $this->ledgerRows->invoice($maker, [900]);

        $this->pay($invoice, KeysAlone::headers($made), 900)->assertStatus(202)->assertJsonPath('charge.payer.id', $maker->public_id);

        $charge = $this->stored(Charge::class)->where('person_id', $maker->id)->sole();
        $this->assertSame([null, $made->key->id, false], [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id, $charge->payer_present], 'A key is never the payer present.');
    }

    public function test_a_key_without_either_permission_is_refused_and_charges_nothing(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        $payer = $this->payerOwing($plugin, 1500);
        $noPay = KeysAlone::make($this->app, $this->people, [Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $noMatter = KeysAlone::make($this->app, $this->people, [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->pay($payer['invoice'], KeysAlone::headers($noPay))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->pay($payer['invoice'], KeysAlone::headers($noMatter))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.billing.run');
        $this->work();

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer['person']->id)->count(), 'Nothing is charged.');
        $this->assertSame(1500, $this->app->make(LedgerReader::class)->view($payer['invoice'])->owed(), 'Nothing more is owed, and nothing is paid.');
    }

    public function test_a_persons_payments_are_unchanged_and_name_the_person_by_a_token_and_beside_the_frontends_key(): void
    {
        $this->freezeTime();
        $this->reauthentications->given = true;
        $plugin = $this->fakePlugin();
        [$payer, $own] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $ownInvoice = $this->ledgerRows->invoice($payer, [700]);
        [$admin, $as] = $this->signedIn(self::PAYS);
        [$owner, $token] = $this->signedInWithPersonalToken(self::PAYS, KeyActorChecks::withFactor($this->app, $this->people));
        $byAdmin = $this->payerOwing($plugin, 800);
        $byToken = $this->payerOwing($plugin, 800);
        $beside = $this->payerOwing($plugin, 800);

        $this->pay($ownInvoice, [...$own, ...$this->idempotency()])->assertStatus(202);
        $this->pay($byAdmin['invoice'], [...$as, ...$this->idempotency()])->assertStatus(202);
        $this->pay($byToken['invoice'], [...$token, ...$this->idempotency()])->assertStatus(202);
        $this->pay($beside['invoice'], [...$as, ...KeyActorChecks::frontendKey($this->app), ...$this->idempotency()])->assertStatus(202);

        $this->assertSame([null, null, true], $this->orderedBy($payer), 'The payer pays their own, present.');
        $this->assertSame([$admin->id, null, false], $this->orderedBy($byAdmin['person']));
        $this->assertSame([$owner->id, null, false], $this->orderedBy($byToken['person']));
        $this->assertSame([$admin->id, null, false], $this->orderedBy($beside['person']));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_payment_is_taken(): void
    {
        $this->freezeTime();
        $this->reauthentications->given = true;
        $plugin = $this->fakePlugin();
        $first = $this->payerOwing($plugin, 1500);
        $second = $this->payerOwing($plugin, 1500);
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);
        [$admin, $as] = $this->signedIn(self::PAYS);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE charges DROP COLUMN ordered_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            // The charger, made before, keeps the columns it found; a new one asks again, as after a deploy.
            $this->app->forgetInstance(Charger::class);

            $this->pay($first['invoice'], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't pay invoices with an integration key until the update finishes.");
            $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $first['person']->id)->count());
            $this->pay($second['invoice'], [...$as, ...$this->idempotency()])->assertStatus(202);

            $this->assertSame($admin->id, $this->stored(Charge::class)->where('person_id', $second['person']->id)->sole()->ordered_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    public function test_paying_an_invoice_is_refused_without_its_tag_and_from_one_a_line_waived_since_moved_past_with_nothing_charged(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        [, $as] = $this->signedIn(self::PAYS);

        $this->assertRefusedWithoutTag($this->invoicePayments($plugin), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->invoicePayments($plugin), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_and_a_token_and_a_key_are_held_to_the_tag_as_a_person_is(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        [, $as] = $this->signedIn(self::PAYS);
        [, $token] = $this->signedInWithPersonalToken(self::PAYS, KeyActorChecks::withFactor($this->app, $this->people));
        // A key holds what it is given and no more: it reads the invoice, so it drew a version of it.
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [...self::PAYS, Permission::MoneyInvoiceView]));
        $write = $this->invoicePayments($plugin)['payInvoiceWithSavedMethod'];

        $this->assertWeakAndAnyRefused($write, $as);
        $this->assertGuardedFor($write, $token, 'A personal token');
        $this->assertGuardedFor($write, $key, 'An integration key');
    }

    /**
     * Paying an invoice with the payer's saved method, the invoice's tag guarding what is paid: another admin
     * waives part of a line meanwhile, so the amount shown is not the amount owed.
     *
     * @param  InstalledPlugin  $plugin  The plugin each payer's method is saved with.
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function invoicePayments(InstalledPlugin $plugin): array
    {
        $invoiceAt = fn (string $read): Invoice => $this->stored(Invoice::class)->where('public_id', basename($read))->firstOrFail();

        return [
            'payInvoiceWithSavedMethod' => [
                'record' => fn (): string => '/api/v1/invoices/'.$this->payerOwing($plugin, 1500)['invoice']->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/pay', $this->shownToPay(basename($read), $headers), [...$headers, ...$this->idempotency()]),
                'meanwhile' => function (string $read) use ($invoiceAt): void {
                    $invoice = $invoiceAt($read);
                    $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $this->linesOf($invoice)[0], LedgerAdjustmentType::Waive, 500, 'Waived meanwhile.', ActedBy::system()));
                },
                'stored' => fn (string $read): array => [
                    DB::table('charges')->where('person_id', $invoiceAt($read)->payer_person_id)->count(),
                    DB::table('payments')->where('payer_person_id', $invoiceAt($read)->payer_person_id)->count(),
                    DB::table('payment_allocations')->count(),
                ],
            ],
        ];
    }

    /**
     * Pay an invoice with its payer's saved method, through the API.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @param  ?int  $shown  The amount the caller knows is due, sent as `expectedTotal`, for a key that reads no
     *                       invoice; null for the amount the caller's own read gives.
     * @return TestResponse<Response>
     */
    private function pay(Invoice $invoice, array $headers, ?int $shown = null): TestResponse
    {
        if ($shown === null) {
            return $this->payInvoiceFromRead($invoice->public_id, $headers);
        }

        return $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/pay', ['expectedTotal' => ['amount' => $shown, 'currency' => $invoice->currency]], $headers);
    }

    /**
     * A new payer with a saved method that succeeds, owing an invoice of a general fee.
     *
     * @param  InstalledPlugin  $plugin  The plugin the method is saved with.
     * @param  int  $amount  What the invoice owes, in minor units.
     * @return array{person: Person, invoice: Invoice}
     */
    private function payerOwing(InstalledPlugin $plugin, int $amount): array
    {
        $person = $this->people->person();
        $this->savedFake($person, $plugin);

        return ['person' => $person, 'invoice' => $this->ledgerRows->invoice($person, [$amount])];
    }

    /**
     * Who the one charge of a payer was ordered by, and whether the payer was present.
     *
     * @param  Person  $payer  The payer.
     * @return array{0: ?int, 1: ?int, 2: bool}
     */
    private function orderedBy(Person $payer): array
    {
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();

        return [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id, $charge->payer_present];
    }

    /**
     * The person who made a key.
     *
     * @param  MadeKey  $made  The key.
     */
    private function makerOf(MadeKey $made): Person
    {
        $maker = $this->app->make(IntegrationKeyService::class)->makersOf([$made->key])[$made->key->id] ?? null;
        $this->assertInstanceOf(Person::class, $maker);

        return $maker;
    }

    /**
     * A fresh idempotency key, as a header.
     *
     * @return array<string, string>
     */
    private function idempotency(): array
    {
        return ['Idempotency-Key' => 'pay-'.$this->unknownId()->value];
    }
}
