<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Checkouts\Checkout;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\Audit\PersonFieldTrail;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * setPaymentCompanyReference through the whole API layer (docs/design.md PAY-10, PAY-50, D217, SEC-10):
 * an admin gives the payment company's own id for the charge of a payment the import brought; the plugin
 * the setting names for its source, on with a no in every column of the payment settings, reads that
 * charge before anything is written, and the id is kept only where the charge matches; an admin's read
 * then gives it and the payer's does not; each refusal keeps nothing; and with the id, the payment is
 * given back through that plugin, in part and then the rest, while no checkout, saving or admin's charge
 * reaches it.
 */
final class PaymentCompanyReferenceTest extends PaymentReportsTestCase
{
    use GuardedWrites;
    use PersonFieldTrail;

    private InstalledPlugin $plugin;

    private InstalledPlugin $source;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->source = $this->importSource();
        $this->plugin = $this->fakePlugin([], PluginState::InUse);
        GivenPaymentPluginUses::remove($this->settings, $this->plugin);
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $this->plugin->id->value]);
        $this->forgetWorkers();
        $this->reauthentications->given = true;
    }

    public function test_a_charge_that_matches_is_kept_an_admin_reads_it_and_the_payer_does_not(): void
    {
        [$payment, $payer] = $this->imported(1800, '4242');
        $id = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now(), '4242');
        [, $as] = $this->admin();

        $this->set($payment, $id, $as)->assertStatus(200)->assertJsonPath('id', $payment->public_id)->assertJsonPath('companyReference', $id)->assertHeader('Cache-Control', 'no-store');
        $this->set($payment, $id, $as)->assertStatus(200)->assertJsonPath('companyReference', $id);

        $this->assertSame($id, $this->stored(ImportedPaymentDetail::class)->where('payment_id', $payment->id)->sole()->company_reference);
        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, null, $as)->assertStatus(200)->assertJsonPath('companyReference', $id);
        [, $own] = $this->signedIn(person: $payer);
        $read = $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, null, $own)->assertStatus(200);
        $this->assertArrayNotHasKey('companyReference', (array) $read->json(), 'The payer\'s read leaves it out.');
    }

    public function test_the_payers_ledger_lock_is_not_held_while_the_payment_company_is_asked(): void
    {
        [$payment] = $this->imported(1800, '4242');
        $id = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now(), '4242');
        [, $as] = $this->admin();
        $locks = $this->app->make(NamedLock::class);
        $held = [];
        $this->company->whileAsked['readChargeMadeElsewhere'] = static function () use (&$held, $locks, $payment): void {
            $held[] = $locks->isHeld(Ledger::payerLock($payment->payer_person_id));
        };

        $this->set($payment, $id, $as)->assertStatus(200)->assertJsonPath('companyReference', $id);

        $this->assertSame([false], $held, 'The company is asked once, and no write of the payer\'s money waits on it.');
    }

    public function test_the_imported_cards_last_digits_are_kept_apart_shown_to_nobody_and_removable(): void
    {
        $digits = (string) random_int(1000, 9999);
        [$payment, $payer] = $this->imported(1800, $digits);

        $detail = $this->stored(ImportedPaymentDetail::class)->where('payment_id', $payment->id)->sole();

        $this->assertSame($digits, $detail->card_last_digits);
        $this->assertPersonFieldsKeptApart('importedPaymentDetail', $detail->public_id, $payer->public_id, ['cardLastDigits' => [$digits, null]]);
    }

    public function test_each_charge_that_does_not_match_is_refused_naming_the_fact_and_nothing_is_kept(): void
    {
        [$payment] = $this->imported(1800, '4242');
        [, $as] = $this->admin();
        $voided = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now());
        $this->company->voidedElsewhere[$voided] = true;
        $own = $this->paid([1800]);
        $carried = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now());
        [$other] = $this->imported(1800, null);
        $this->actors->actingAs(self::importActor(), fn (): bool => DB::transaction(fn (): bool => $this->app->make(ImportedPaymentDetails::class)->keep($other, $carried, null)));
        $cases = [
            'not at the company' => ['unknown'.bin2hex(random_bytes(6)), 'The payment company has no charge with that ID.'],
            'not taken' => [$this->company->chargedElsewhere(1800, self::CURRENCY, $this->now(), taken: false), 'That charge did not go through.'],
            'voided' => [$voided, 'That charge was voided, so nothing of it was kept.'],
            'made here' => [(string) $own['charge']->company_reference, null],
            'another amount' => [$this->company->chargedElsewhere(1700, self::CURRENCY, $this->now()), 'That charge is for $17.00, and this payment is $18.00.'],
            'another currency' => [$this->company->chargedElsewhere(1800, 'EUR', $this->now()), 'That charge is for €18.00, and this payment is $18.00.'],
            'days apart' => [$this->company->chargedElsewhere(1800, self::CURRENCY, $this->now()->modify('-3 days')), null],
            'another card' => [$this->company->chargedElsewhere(1800, self::CURRENCY, $this->now(), '1111'), 'That charge was paid with a card ending 1111, and this payment with one ending 4242.'],
            'carried by another payment' => [$carried, 'Another payment carries this charge ID already.'],
        ];

        foreach ($cases as $how => [$id, $words]) {
            $refused = $this->set($payment, $id, $as)->assertStatus(422)->assertJsonPath('error.code', 'chargeNotMatched');
            $this->assertIsString($refused->json('error.fields.companyReference'), $how);
            if ($words !== null) {
                $this->assertSame($words, $refused->json('error.message'), $how);
            }
        }
        $this->assertNull($this->app->make(ImportedPaymentDetails::class)->of($payment)?->company_reference, 'Nothing is kept.');
    }

    public function test_a_payment_not_imported_a_source_with_no_plugin_that_can_a_plugin_off_and_a_company_not_answering_are_refused(): void
    {
        [, $as] = $this->admin();
        [$payment] = $this->imported(1800, null);
        $id = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now());
        $taken = $this->paid([1800]);

        $this->set($taken['payment'], $id, $as)->assertStatus(422)->assertJsonPath('error.code', 'notRefundableHere');
        $this->company->answersWrong['readChargeMadeElsewhere'] = 'unavailable';
        $this->set($payment, $id, $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        unset($this->company->answersWrong['readChargeMadeElsewhere']);
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsChargesMadeElsewhere));
        $cannot = $this->fakePlugin(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)], PluginState::InUse);
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $cannot->id->value]);
        $this->forgetWorkers();
        $this->set($payment, $id, $as)->assertStatus(422)->assertJsonPath('error.code', 'notRefundableHere');
        $off = $this->fakePlugin([], PluginState::Off);
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $off->id->value]);
        $this->forgetWorkers();
        $this->set($payment, $id, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');

        $this->assertNull($this->app->make(ImportedPaymentDetails::class)->of($payment)?->company_reference);
    }

    public function test_once_a_refund_is_confirmed_the_id_is_not_changed_and_a_member_or_one_with_no_reauthentication_changes_nothing(): void
    {
        [$payment, $payer] = $this->imported(1800, null);
        $id = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now());
        [, $as] = $this->admin();
        $this->set($payment, $id, $as)->assertStatus(200);
        $this->confirmed($this->stored(Payment::class)->whereKey($payment->id)->sole(), 500);

        $this->set($payment, $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now()), $as)->assertStatus(409)->assertJsonPath('error.code', 'refundUnderWay');
        $this->reauthentications->given = false;
        $this->set($payment, $id, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        [, $member] = $this->signedIn(person: $payer);
        $this->set($payment, $id, $member)->assertStatus(403);
        [, $stranger] = $this->signedIn();
        $this->set($payment, $id, $stranger)->assertStatus(403);
        $this->callOperationFromRead('PUT', '/api/v1/payments/'.$payment->public_id.'/companyReference', ['companyReference' => $id, 'extra' => 1], $as)->assertStatus(400);

        $this->assertSame($id, $this->app->make(ImportedPaymentDetails::class)->of($payment)?->company_reference);
    }

    public function test_with_its_id_a_payment_is_given_back_through_a_plugin_with_a_no_in_every_column_in_part_and_then_the_rest(): void
    {
        [$payment] = $this->imported(1800, null);
        $id = $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now());
        [, $as] = $this->admin();
        $this->set($payment, $id, $as)->assertStatus(200);
        $body = static fn (int $amount): array => ['amount' => ['amount' => $amount, 'currency' => self::CURRENCY], 'reason' => 'Paid twice before the move.'];

        $first = $this->confirmed($payment, 1000);
        $this->work();
        $this->callOperationFromRead('POST', '/api/v1/payments/'.$payment->public_id.'/refundOrders', $body(801), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
        $rest = $this->confirmed($payment, 800);
        $this->work();

        $this->assertSame([PaymentReportsRefundState::Succeeded, PaymentReportsRefundState::Succeeded], [$this->fresh($first)->state, $this->fresh($rest)->state]);
        $this->assertSame(1800, (int) $this->stored(RefundLine::class)->whereIn('refund_id', $this->stored(Refund::class)->select('id')->where('payment_id', $payment->id))->sum('amount'));
        $this->assertSame(0, $this->company->leftOf($this->company->madeElsewhere[$id]), 'The company gave back the part, then the rest.');
    }

    public function test_the_plugin_named_for_the_source_begins_no_checkout_saves_no_method_and_takes_no_admin_s_charge(): void
    {
        [$payer, $own] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $held = $this->people->person();
        $this->savedFake($held, $this->plugin);
        $checkouts = $this->stored(Checkout::class)->count();

        $this->callOperationFromRead('POST', '/api/v1/checkouts', ['invoiceIds' => [$this->ledgerRows->invoice($payer, [600])->public_id], 'pluginId' => $this->plugin->id->value], $own)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/paymentMethods/save', ['pluginId' => $this->plugin->id->value], $own)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$this->ledgerRows->invoice($held, [800])->public_id.'/pay', ['expectedTotal' => ['amount' => 800, 'currency' => self::CURRENCY]], $admin)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');

        $this->assertSame($checkouts, $this->stored(Checkout::class)->count(), 'No checkout is begun.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $held->id)->count(), 'Nothing is charged.');
        $this->assertSame([], array_column((array) $this->callOperation('GET', '/api/v1/paymentPlugins?use=recurringCharges')->assertStatus(200)->json('items'), 'id'));
    }

    public function test_setting_a_charge_id_is_refused_without_the_payments_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->admin();
        [, $other] = $this->admin();
        $writes = [
            'setPaymentCompanyReference' => [
                'record' => fn (): string => '/api/v1/payments/'.$this->imported(1800, '4242')[0]->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/companyReference', ['companyReference' => $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now(), '4242')], $headers),
                'meanwhile' => function (string $read) use ($other): void {
                    $this->callOperation('PUT', $read.'/companyReference', ['companyReference' => $this->company->chargedElsewhere(1800, self::CURRENCY, $this->now(), '4242')], $this->withTagOf($read, $other))->assertStatus(200);
                },
                'stored' => static fn (string $read): array => (array) DB::table('imported_payment_details')->where('payment_id', DB::table('payments')->where('public_id', basename($read))->value('id'))->first(),
            ],
        ];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    /**
     * Give a payment's charge id through the operation.
     *
     * @param  Payment  $payment  The payment.
     * @param  string  $companyReference  The id.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function set(Payment $payment, string $companyReference, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/payments/'.$payment->public_id.'/companyReference', ['companyReference' => $companyReference], $as);
    }

    /**
     * The time now.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
    }

    /**
     * A payment the import brought, received today, of a line it brought, for a new payer, with no
     * payment company's id, and the card's last digits where the source gave them.
     *
     * @param  int  $amount  What was paid, in minor units.
     * @param  ?string  $cardLastDigits  The card's last four digits the source gave; null for none.
     * @return array{0: Payment, 1: Person}
     */
    private function imported(int $amount, ?string $cardLastDigits): array
    {
        $payer = $this->people->person(name: 'Imported Payer');
        $line = new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A fee brought from before', new Money($amount, self::CURRENCY)));
        $sourceId = $this->unknownId()->value;
        $payment = $this->actors->actingAs(self::importActor(), function () use ($payer, $line, $sourceId, $amount, $cardLastDigits): Payment {
            return DB::transaction(function () use ($payer, $line, $sourceId, $amount, $cardLastDigits): Payment {
                $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::ByHand, [$line], $this->ledgerRows->day(0), originKey: 'import:'.$this->source->id->value.':invoice:'.$sourceId));
                $this->assertInstanceOf(Invoice::class, $invoice);
                $payment = $this->ledger()->bringPayment(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Plugin, MoneyImport::paymentKey($this->source->id->value, $sourceId), $this->ledgerRows->day(0), $this->linesOf($invoice)));
                $this->assertInstanceOf(Payment::class, $payment);
                $this->app->make(ImportedPaymentDetails::class)->keep($payment, null, $cardLastDigits, []);

                return $payment;
            });
        });

        return [$payment, $payer];
    }

    /**
     * Place an import source and install it, so a payment it brought names it.
     */
    private function importSource(): InstalledPlugin
    {
        $this->app->instance(HeldRecords::class, new HeldRecords);
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }
}
