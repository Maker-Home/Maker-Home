<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;

/**
 * orderRefund and confirmRefundOrder of a payment that the import brought (docs/design.md PAY-10, D217,
 * API-4): one that carries the payment company's own id for its charge is given back through the plugin
 * the setting names for its import source, with the same two calls, the same never-twice rules and the
 * same refusals as one taken here, whole or in part; one with no such id, of a source the setting does
 * not name, or through a plugin that does not refund a charge made elsewhere, is refused in plain words;
 * and a payer the caller may not be given is answered as an unknown id.
 */
final class ImportedPaymentRefundTest extends PaymentReportsTestCase
{
    private InstalledPlugin $plugin;

    private InstalledPlugin $source;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->source = $this->importSource();
        $this->plugin = $this->fakePlugin();
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $this->plugin->id->value]);
        $this->forgetWorkers();
    }

    public function test_an_imported_payment_is_given_back_once_through_its_company_s_plugin_with_its_id(): void
    {
        $imported = $this->imported(1800);
        [$admin, $as] = $this->admin();
        $key = $this->key();

        $first = $this->callOperationFromRead('POST', $this->orderPath($imported['payment']), ['amount' => ['amount' => 1800, 'currency' => self::CURRENCY], 'reason' => 'Paid twice before the move.'], [...$as, ...$key])
            ->assertStatus(201)->assertJsonPath('state', 'awaitingConfirmation')->assertJsonPath('movesPaidThroughBack', false)->assertHeader('Cache-Control', 'no-store');
        $again = $this->callOperationFromRead('POST', $this->orderPath($imported['payment']), ['amount' => ['amount' => 1800, 'currency' => self::CURRENCY], 'reason' => 'Paid twice before the move.'], [...$as, ...$key])->assertStatus(201);
        $this->assertSame($first->json('id'), $again->json('id'), 'The same press sent again orders one refund.');
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $imported['payment']->id)->count());
        $order = $this->stored(RefundOrder::class)->where('public_id', (string) $first->json('id'))->sole();
        $this->assertSame([null, $imported['companyReference'], $this->plugin->recordId], [$order->charge_id, $order->charge_company_reference, $order->plugin_id]);

        $confirm = [...$as, ...$this->key()];
        $this->callOperationFromRead('POST', $this->confirmPath($order->public_id), null, $confirm)->assertStatus(202)->assertJsonPath('state', 'ordered');
        $this->callOperationFromRead('POST', $this->confirmPath($order->public_id), null, $confirm)->assertStatus(202);
        $this->work();
        $this->work();

        $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'succeeded')->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$order->public_id => 1], $this->company->givenBack, 'The company gave the money back once.');
        $this->assertSame(0, $this->company->leftOf($this->company->madeElsewhere[(string) $imported['companyReference']]), 'The whole of the charge made elsewhere went back.');
        $refund = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertSame([$imported['payment']->id, $admin->id], [$refund->payment_id, $refund->made_by_person_id]);
    }

    public function test_part_of_an_imported_payment_then_the_rest_goes_back_and_more_than_was_paid_is_refused(): void
    {
        $imported = $this->imported(1800);
        [, $as] = $this->admin();
        $body = static fn (int $amount): array => ['amount' => ['amount' => $amount, 'currency' => self::CURRENCY], 'reason' => 'Back.'];

        $this->callOperationFromRead('POST', $this->orderPath($imported['payment']), $body(1801), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
        $this->confirmed($imported['payment'], 1000);
        $this->work();
        $this->callOperationFromRead('POST', $this->orderPath($imported['payment']), $body(801), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
        $this->confirmed($imported['payment'], 800);
        $this->work();

        $this->assertSame(1800, (int) $this->stored(RefundLine::class)->whereIn('refund_id', $this->stored(Refund::class)->select('id')->where('payment_id', $imported['payment']->id))->sum('amount'));
        $this->assertSame(0, $this->company->leftOf($this->company->madeElsewhere[(string) $imported['companyReference']]), 'The company gave back the part, then the rest.');
        $this->callOperationFromRead('POST', $this->orderPath($imported['payment']), $body(1), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
    }

    public function test_an_imported_payment_with_no_company_id_of_a_source_not_named_or_through_a_plugin_that_cannot_is_refused(): void
    {
        [, $as] = $this->admin();
        $body = ['amount' => ['amount' => 500, 'currency' => self::CURRENCY], 'reason' => 'Back.'];
        $noId = $this->imported(500, withCompanyId: false)['payment'];
        $named = $this->imported(500)['payment'];

        $this->callOperationFromRead('POST', $this->orderPath($noId), $body, [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'notRefundableHere')
            ->assertJsonPath('error.message', 'This payment was not charged through this system, so it is refunded where it was made.');
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, []);
        $this->callOperationFromRead('POST', $this->orderPath($named), $body, [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'notRefundableHere');
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsChargesMadeElsewhere));
        $cannot = $this->fakePlugin(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $cannot->id->value]);
        $this->forgetWorkers();
        $this->callOperationFromRead('POST', $this->orderPath($named), $body, [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'notRefundableHere');

        $this->assertSame(0, $this->stored(RefundOrder::class)->whereIn('payment_id', [$noId->id, $named->id])->count());
    }

    public function test_an_imported_payment_of_a_payer_whose_money_the_caller_may_not_see_is_refused_as_an_unknown_id_is(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $imported = $this->imported(1800);
        $body = ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'reason' => 'Back.'];

        $orderIt = $this->callOperationFromRead('POST', $this->orderPath($imported['payment']), $body, [...$as, ...$this->key()]);
        $unknown = $this->callOperationFromRead('POST', '/api/v1/payments/'.$this->unknownId()->value.'/refundOrders', $body, [...$as, ...$this->key()]);

        $orderIt->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.account.view');
        $this->assertSame($orderIt->getContent(), $unknown->getContent());
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $imported['payment']->id)->count());
    }

    public function test_an_imported_refund_the_company_has_not_answered_is_sent_again_under_its_key_and_gives_back_once(): void
    {
        $imported = $this->imported(1800);
        $this->company->actsWithoutAnswering = ['refund'];
        $order = $this->confirmed($imported['payment'], 1800);
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Sending, $this->fresh($order)->state, 'Never failed by a guess.');

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settleRefunds();
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $this->assertSame([$order->public_id => 1], $this->company->givenBack, 'A refund whose answer was lost is given back once.');
    }

    public function test_an_imported_payment_is_given_back_through_its_source_s_plugin_with_every_column_of_the_payment_settings_at_no(): void
    {
        $imported = $this->imported(1800);
        $this->settings->set(PaymentsSettings::PLUGIN_USES, PaymentsSettings::noUses());

        $order = $this->confirmed($imported['payment'], 1800);
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $this->assertSame($this->plugin->recordId, $order->plugin_id, 'The plugin the setting names for its source gave it back.');
        $this->assertSame([$order->public_id => 1], $this->company->givenBack);
    }

    /**
     * A payment the import brought, of a line it brought, for a new payer, with the payment company's own
     * id for a charge it made before the system where one is asked for.
     *
     * @param  int  $amount  What was paid, in minor units.
     * @param  bool  $withCompanyId  Whether the source gave the company's id for its charge.
     * @return array{payment: Payment, payer: Person, companyReference: ?string}
     */
    private function imported(int $amount, bool $withCompanyId = true): array
    {
        $payer = $this->people->person(name: 'Imported Payer');
        $line = new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A fee brought from before', new Money($amount, self::CURRENCY)));
        $sourceId = $this->unknownId()->value;
        $companyReference = $withCompanyId ? $this->company->chargedElsewhere($amount, self::CURRENCY, $this->app->make(ClockInterface::class)->now()) : null;
        $payment = $this->actors->actingAs(self::importActor(), function () use ($payer, $line, $sourceId, $amount, $companyReference): Payment {
            return DB::transaction(function () use ($payer, $line, $sourceId, $amount, $companyReference): Payment {
                $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::ByHand, [$line], $this->ledgerRows->day(0), originKey: 'import:'.$this->source->id->value.':invoice:'.$sourceId));
                $this->assertInstanceOf(Invoice::class, $invoice);
                $payment = $this->ledger()->bringPayment(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Plugin, MoneyImport::paymentKey($this->source->id->value, $sourceId), $this->ledgerRows->day(0), $this->linesOf($invoice)));
                $this->assertInstanceOf(Payment::class, $payment);
                $this->app->make(ImportedPaymentDetails::class)->keep($payment, $companyReference, null, []);

                return $payment;
            });
        });

        return ['payment' => $payment, 'payer' => $payer, 'companyReference' => $companyReference];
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

    /**
     * The path that orders a refund of a payment.
     *
     * @param  Payment  $payment  The payment.
     */
    private function orderPath(Payment $payment): string
    {
        return '/api/v1/payments/'.$payment->public_id.'/refundOrders';
    }

    /**
     * The path that confirms an order.
     *
     * @param  string  $orderId  The order's id.
     */
    private function confirmPath(string $orderId): string
    {
        return '/api/v1/refundOrders/'.$orderId.'/confirm';
    }
}
