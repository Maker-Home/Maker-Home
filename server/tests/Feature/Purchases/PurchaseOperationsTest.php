<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseState;
use App\Models\Agreements\AgreementSignature;
use App\Models\Checkouts\Checkout;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Payments\PaymentMethods;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Services\Purchases\Purchases;
use App\Support\Payments\PaymentsSettings;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Seams\FakeCheckoutGuard;

/**
 * The purchases' own operations (docs/design.md PAY-2, AGR-2, SEC-12): each against what it declares, the
 * secret as the credential, the agreements, completing with nothing to pay, canceling, and what a checkout
 * of a purchase saves and asks the guard.
 */
final class PurchaseOperationsTest extends PurchasesTestCase
{
    public function test_a_purchase_is_reached_by_its_secret_alone_and_an_undeclared_field_is_refused(): void
    {
        $started = $this->purchases->made([900]);
        $id = $started->view->purchase->public_id;
        $wrong = 'not-the-secret-'.$this->unknownId()->value;

        $this->callOperation('GET', '/api/v1/purchases/'.$id.'?secret='.$wrong)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/purchases/'.$this->unknownId()->value.'?secret='.$wrong)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/purchases/'.$id)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/cancellation', ['secret' => $wrong])->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/completion', ['secret' => $started->secret, 'extra' => true])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->read($started)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $id)->assertJsonPath('state', 'open')->assertJsonPath('type', 'eventRegistration')
            ->assertJsonPath('subject.type', 'event')->assertJsonPath('quantity', 1)->assertJsonPath('price.total.amount', 900)
            ->assertJsonPath('discountCodeApplied', false)->assertJsonPath('checkoutId', null)->assertJsonPath('made', []);
        $this->assertNull($this->stand($started)->canceled_at, 'A wrong secret changed nothing.');
        $this->assertNotSame($started->secret, $this->stand($started)->secret_fingerprint, 'Only the fingerprint of the secret is kept.');
    }

    public function test_a_checkout_of_a_purchase_is_refused_without_an_idempotency_key(): void
    {
        $started = $this->purchases->made([800]);
        $this->freshKeyForEachWrite = false;

        $this->startCheckout($started)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
    }

    public function test_an_agreement_asked_holds_the_checkout_back_until_it_is_signed_and_is_recorded_at_its_moment(): void
    {
        [$agreement, $version] = $this->agreement();
        $this->type->agreements = [[$version, 0, true]];
        $started = $this->purchases->made([1000]);

        $this->read($started)->assertJsonPath('agreements.0.documentId', $agreement->public_id)->assertJsonPath('agreements.0.signed', false)->assertJsonPath('agreements.0.required', true);
        $this->startCheckout($started)->assertStatus(422)->assertJsonPath('error.code', 'agreementNeeded')->assertJsonPath('error.fields.'.$agreement->public_id, 'This agreement is to be read and signed first.');
        $this->sign($started, $agreement->public_id, $version->number + 1)->assertStatus(409)->assertJsonPath('error.code', 'versionNotCurrent');
        $this->sign($started, 'noSuchAgreement', 1)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->freezeSecond();
        $signedAt = now()->toImmutable();
        $this->sign($started, $agreement->public_id, $version->number)->assertStatus(200)->assertJsonPath('agreements.0.signed', true);

        $this->travel(5)->minutes();
        $newer = DB::transaction(fn (): DocumentVersion => $this->app->make(TestAgreements::class)->publish($agreement, 'A newer text.'));
        $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $signature = $this->stored(AgreementSignature::class)->where('person_id', $purchase->buyer_person_id)->sole();
        $this->assertSame($version->id, $signature->document_version_id, 'The version signed is recorded, though a newer one was published since.');
        $this->assertNotSame($newer->id, $signature->document_version_id);
        $this->assertSame($signedAt->getTimestamp(), $signature->signed_at->getTimestamp(), 'It is recorded at the moment it was signed.');
        $this->assertSame(AgreementSigningPlace::Registering, $signature->place);
    }

    public function test_a_purchase_with_nothing_to_pay_is_completed_while_public_checkout_is_paused(): void
    {
        $guard = new FakeCheckoutGuard;
        $guard->pause();
        $this->app->instance(CheckoutGuard::class, $guard);
        $free = $this->purchases->made([]);
        $paid = $this->purchases->made([600]);

        $this->startCheckout($free)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $this->startCheckout($paid)->assertJsonPath('error.code', 'checkoutPaused');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$paid->view->purchase->public_id.'/completion', ['secret' => $paid->secret])->assertStatus(409)->assertJsonPath('error.code', 'paymentNeeded');
        $completed = $this->callOperationFromRead('POST', '/api/v1/purchases/'.$free->view->purchase->public_id.'/completion', ['secret' => $free->secret])
            ->assertStatus(200)->assertJsonPath('state', 'completed')->assertJsonPath('made', [])->assertJsonPath('price.total.amount', 0);
        $this->assertNotNull($completed->json('completedAt'));
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$free->view->purchase->public_id.'/completion', ['secret' => $free->secret])->assertStatus(200)->assertJsonPath('state', 'completed');

        $this->assertSame(1, $this->type->places, 'Completing twice places once.');
        $this->assertSame(1, $this->type->placedTold);
        $this->assertNull($this->stand($free)->invoice_id, 'A purchase with no line raises no invoice.');
        $this->assertCount(1, $guard->attempts, 'Only the checkout of the purchase with something to pay asked the guard; completing asks none.');
    }

    public function test_what_the_type_refuses_holds_the_checkout_back(): void
    {
        $started = $this->purchases->made([700]);
        $this->type->refusal = new Refusal(RefusalCode::AgreementNeeded, 'This class cannot be registered for until its agreement is set up.', 'The type refuses it now.');

        $this->startCheckout($started)->assertStatus(422)->assertJsonPath('error.message', 'This class cannot be registered for until its agreement is set up.');
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $started->view->purchase->id)->count(), 'No checkout was begun.');
    }

    public function test_a_purchase_canceled_keeps_its_details_for_the_purge_and_is_never_paid(): void
    {
        $started = $this->purchases->made([500]);

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancellation', ['secret' => $started->secret])->assertStatus(200)->assertJsonPath('state', 'canceled');

        $this->assertNotNull($this->app->make(PurchaseDetailsStore::class)->of($this->stand($started)), 'Kept, so a late payment can still be told.');
        $this->startCheckout($started)->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancellation', ['secret' => $started->secret])->assertStatus(200)->assertJsonPath('state', 'canceled');
    }

    public function test_a_purchase_being_paid_is_not_canceled(): void
    {
        $started = $this->purchases->made([500]);
        $begun = $this->startCheckout($started)->assertStatus(201);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancellation', ['secret' => $started->secret])->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->startCheckout($started)->assertJsonPath('error.code', 'paymentUnderWay');
    }

    public function test_the_guard_is_asked_with_the_email_and_the_event_and_a_buyer_signed_in_is_counted_as_themselves(): void
    {
        $guard = new FakeCheckoutGuard;
        $this->app->instance(CheckoutGuard::class, $guard);
        $this->type->eventId = 'anEventOfTheTest';
        $email = 'guarded-'.bin2hex(random_bytes(5)).'@example.org';
        $typed = $this->purchases->made([400], email: $email);
        [$member, $as] = $this->signedIn();
        $own = $this->purchases->made([400], $member);

        $this->startCheckout($typed)->assertStatus(201);
        $this->startCheckout($own, [], $as)->assertStatus(201);

        $this->assertSame($email, $guard->attempts[0]->email);
        $this->assertSame('anEventOfTheTest', $guard->attempts[0]->eventId);
        $this->assertNull($guard->attempts[0]->payerPersonId);
        $this->assertSame($member->public_id, $guard->attempts[1]->payerPersonId, 'A buyer signed in buying for themselves is counted as themselves.');
        $this->startCheckout($own)->assertStatus(201);
        $this->assertNull($guard->attempts[2]->payerPersonId, 'A caller who is not the buyer signed in is not.');
    }

    public function test_the_card_is_saved_where_the_type_saves_it_and_a_saved_method_is_kept(): void
    {
        $saving = $this->purchases->made([2000], savesMethod: true);
        $this->pay($saving);
        $buyer = $this->stored(Person::class)->whereKey($this->stand($saving)->buyer_person_id)->sole();
        $this->assertNotNull($this->app->make(PaymentMethods::class)->savedFor($buyer), 'The card entered is the new buyer\'s saved method.');

        $seat = $this->purchases->made([2000]);
        $this->pay($seat);
        $other = $this->stored(Person::class)->whereKey($this->stand($seat)->buyer_person_id)->sole();
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($other), 'A seat saves no card.');
        $this->startCheckout($this->purchases->made([2000]), ['saveMethod' => true])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        [$member] = $this->signedIn();
        $kept = $this->savedFake($member, $this->plugin);
        $again = $this->purchases->made([2000], $member, savesMethod: true);
        $begun = $this->startCheckout($again)->assertStatus(201)->assertJsonPath('checkout.savesMethod', false);
        $this->assertSame(CheckoutMethodSaving::None, $this->checkoutOf((string) $begun->json('checkout.id'))->method_saving);
        $this->startCheckout($this->purchases->made([2000], $member), ['saveMethod' => true])->assertJsonPath('error.code', 'methodAlreadySaved');
        $this->assertSame($kept->id, $this->app->make(PaymentMethods::class)->savedFor($member)?->id, 'A buyer with a saved method keeps it.');
    }

    public function test_a_purchase_past_its_time_is_refused_before_any_charge_is_ordered(): void
    {
        $started = $this->purchases->made([1300]);
        $begun = $this->startCheckout($started)->assertStatus(201);
        $this->travel(PurchaseFixture::SECONDS + 1)->seconds();

        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
        $this->startCheckout($started)->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');

        $this->assertSame(0, $this->stored(Charge::class)->where('public_id', $this->checkoutOf((string) $begun->json('checkout.id'))->charge_reference)->count(), 'No charge was ordered.');
        $this->read($started)->assertJsonPath('state', 'expired');
    }

    public function test_a_charge_not_settled_keeps_a_purchase_open_past_its_time_and_completes_it_when_it_settles(): void
    {
        $started = $this->purchases->made([1100]);
        $this->company->actsWithoutAnswering = ['completeCheckout'];
        [$id] = $this->pay($started);
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole()->state);

        $this->travel(PurchaseFixture::SECONDS + 1)->seconds();
        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->stand($started)), 'A charge not settled keeps it open.');

        $this->travel($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS) + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
    }

    /**
     * A new agreement of the test's own, with its first version.
     *
     * @return array{0: Document, 1: DocumentVersion}
     */
    private function agreement(): array
    {
        $book = $this->app->make(TestAgreements::class);
        $made = DB::transaction(fn (): Document => $book->create('Liability release', 'The first text.', false, null));
        $this->assertInstanceOf(Document::class, $made);

        return [$made, $book->currentVersions([$made])[$made->id]];
    }

    /**
     * Sign an agreement of a purchase, as the buyer, through the operation.
     *
     * @param  StartedPurchase  $started  The purchase.
     * @param  string  $key  The agreement's key.
     * @param  int  $number  The version.
     * @return TestResponse<Response>
     */
    private function sign(StartedPurchase $started, string $key, int $number): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/agreementSignatures', ['secret' => $started->secret, 'documentId' => $key, 'versionNumber' => $number, 'nameAsSigned' => 'Sample Buyer']);
    }
}
