<?php

declare(strict_types=1);

namespace Providers\Square\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\ProviderFailure;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Services\Integrations\ProviderFolders;
use App\Support\Integrations\ManifestSetting;
use App\Support\Integrations\ProviderManifest;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Providers\Square\SquareApi;
use Providers\Square\SquareProvider;
use Providers\Square\SquareTerms;
use Tests\Support\Integrations\Conformance\PaymentProviderConformance;

/**
 * The Square provider (docs/design.md section 8.2, PAY-64) passes the `paymentProvider` conformance suite
 * against Square's API as its reference documents it: Square's card fields at a checkout completed only as
 * it was begun, a card saved on file under a customer and charged later, refunds in full and in part and
 * never past what is left, a charge found again by the system's own reference when its answer was lost,
 * and its notifications of a charge. Every call that acts carries a key Square takes, made from the
 * system's; an answer that cannot say whether Square acted is thrown, never refused; and no card reaches
 * the system.
 */
final class SquareProviderTest extends PaymentProviderConformance
{
    /** The provider's world, fresh for each test. */
    private SquareHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SquareHarness;
    }

    /**
     * Its manifest says what the suite is told and fits this server.
     */
    public function test_its_manifest_says_what_the_suite_is_told_and_fits_this_server(): void
    {
        $folder = dirname(__DIR__);
        $manifest = ProviderManifest::read((string) file_get_contents($folder.'/manifest.json'), 'Square');

        $this->assertSame(SquareProvider::class, $manifest->class);
        $this->assertSame($this->abilities(), $manifest->abilities);
        $this->assertSame([PaymentPresentationKind::Fields, 'checkout.js'], [$manifest->presents, $manifest->checkoutScript]);
        $this->assertFileExists($folder.'/checkout.js');
        $this->assertNull(ProviderFolders::unfit($manifest), 'Its class, its versions and its services fit what the registry hands a provider.');
        $this->assertTrue(ProviderFolders::reachesOutside($manifest), 'It reaches Square, so it is never switched on on a developer\'s machine.');
        $this->assertSame(['accessToken', 'signatureKey'], array_values(array_map(static fn (ManifestSetting $setting): string => $setting->key, array_filter($manifest->settings, static fn (ManifestSetting $setting): bool => $setting->secret))));
        $this->assertNotContains(PaymentReports::class, $manifest->services, 'A provider answers its reports and is handed no report seam.');
    }

    /**
     * A checkout loads square's form from hosts its manifest names and shows no secret.
     */
    public function test_a_checkout_loads_square_s_form_from_hosts_its_manifest_names_and_shows_no_secret(): void
    {
        $manifest = ProviderManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Square');

        $live = $this->harness->provider()->beginCheckout($this->checkout($this->reference('show'), 2500, true));
        $sandbox = $this->harness->provider(['sandbox' => true, 'applicationId' => 'sandbox-sq0idb-RecordedApplication01'])->beginCheckout($this->checkout($this->reference('show'), 0, true));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $live);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $sandbox);
        $this->assertSame([SquareProvider::FORM_SCRIPT], $live->presentation->scripts);
        $this->assertSame([SquareProvider::SANDBOX_FORM_SCRIPT], $sandbox->presentation->scripts);
        $this->assertTrue($live->presentation->hosts->within($manifest->checkoutHosts));
        $this->assertTrue($sandbox->presentation->hosts->within($manifest->checkoutHosts));
        $this->assertNotContains('pci-connect.squareupsandbox.com', $live->presentation->hosts->connectHosts, 'A live checkout allows no host of the sandbox.');
        $this->assertNotNull($live->providerReference);
        $this->assertStringStartsWith('sqco_', $live->providerReference);
        $this->assertSame(['applicationId' => RecordedSquare::APPLICATION_ID, 'locationId' => RecordedSquare::LOCATION, 'amount' => '25.00', 'currency' => 'USD', 'intent' => 'CHARGE_AND_STORE', 'saveMethod' => true, 'checkout' => $live->providerReference], $live->presentation->settings);
        $this->assertSame('STORE', $sandbox->presentation->settings['intent']);
        $this->assertStringNotContainsString(RecordedSquare::TOKEN, (string) json_encode([$live, $sandbox]));
        $this->assertSame([], $this->harness->square->requests(), 'Beginning a checkout asks Square nothing.');
    }

    /**
     * A checkout's id names it as it was begun, so another amount or another saving is not it.
     */
    public function test_a_checkout_s_id_names_it_as_it_was_begun_so_another_amount_or_another_saving_is_not_it(): void
    {
        $provider = $this->harness->provider();
        $reference = $this->reference('begun');

        $ids = array_map(static function (array $begun) use ($provider, $reference): ?string {
            $start = $provider->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($begun[0], 'USD'), $begun[1], 'Dues', 'https://frontend.example.org/back', 'https://frontend.example.org/cancel', 'state-of-the-checkout-0001'));

            return $start instanceof PaymentCheckoutStart ? $start->providerReference : null;
        }, [[2500, false], [2500, false], [2600, false], [2500, true]]);
        $another = $this->harness->provider(['accessToken' => 'EAAAnotherAccountsAccessToken000000000'])->beginCheckout($this->checkout($reference, 2500));

        $this->assertSame($ids[0], $ids[1], 'The same checkout begun again has the same id.');
        $this->assertCount(3, array_unique($ids), 'Another amount or another saving is another checkout.');
        $this->assertInstanceOf(PaymentCheckoutStart::class, $another);
        $this->assertNotSame($ids[0], $another->providerReference, 'Only the account that began it makes its id.');
    }

    /**
     * A checkout completed otherwise than it was begun, or without its id, is refused and takes nothing.
     */
    public function test_a_checkout_completed_otherwise_than_it_was_begun_or_without_its_id_is_refused_and_takes_nothing(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout($this->reference('otherwise'), 2500);
        $begun = $this->completion($provider, $request, PaymentOutcome::Succeeded);

        $cheaper = $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, new Money(100, 'USD'), false, 'Dues', $begun->entry, $begun->providerReference));
        $unnamed = $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, false, 'Dues', ['sourceId' => $begun->entry['sourceId']], $begun->providerReference));

        $noId = $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, false, 'Dues', $begun->entry));

        foreach ([$cheaper, $unnamed, $noId] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame([], $this->harness->square->requests(), 'Square is asked nothing for a checkout that is not one begun.');
    }

    /**
     * A charge is found by its reference after the provider's memory was lost.
     */
    public function test_a_charge_is_found_by_its_reference_after_the_provider_s_memory_was_lost(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout($this->reference('forgot'), 1800);
        $made = $provider->completeCheckout($this->completion($provider, $request, PaymentOutcome::Succeeded));
        $this->harness->square->registerSale(900, 63);
        $this->harness->loseMemory();

        $found = $this->harness->provider()->readCharge($request->reference);

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $made);
        $this->assertInstanceOf(PaymentCharge::class, $found);
        $this->assertSame([$made->charge?->providerReference, PaymentOutcome::Succeeded], [$found->providerReference, $found->outcome]);
        $this->assertCount(1, $this->harness->square->requestsTo('GET', 'payments'), 'It looked through the location\'s payments once.');
    }

    /**
     * A reference longer than square keeps is sent as its digest and the charge is found by it.
     */
    public function test_a_reference_longer_than_square_keeps_is_sent_as_its_digest_and_the_charge_is_found_by_it(): void
    {
        $provider = $this->harness->provider();
        $long = $this->checkout('charge-'.str_repeat('x', 50).'-'.bin2hex(random_bytes(8)), 1800);
        $made = $provider->completeCheckout($this->completion($provider, $long, PaymentOutcome::Succeeded));
        $this->harness->loseMemory();

        $found = $this->harness->provider()->readCharge($long->reference);
        $sent = $this->harness->square->requestsTo('POST', 'payments')[0]->data()['reference_id'] ?? null;

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $made);
        $this->assertSame(PaymentOutcome::Succeeded, $made->charge?->outcome);
        $this->assertSame(SquareTerms::squareReference($long->reference), $sent);
        $this->assertSame(SquareTerms::REFERENCE_MAX_LENGTH, strlen((string) $sent));
        $this->assertInstanceOf(PaymentCharge::class, $found);
        $this->assertSame([$long->reference, $made->charge->providerReference], [$found->reference, $found->providerReference]);
    }

    /**
     * A token square says was used is refused as the entry and is no failed charge.
     */
    public function test_a_token_square_says_was_used_is_refused_as_the_entry_and_is_no_failed_charge(): void
    {
        $provider = $this->harness->provider();
        $token = 'cnon:ok-'.bin2hex(random_bytes(4));
        $first = $this->checkout($this->reference('first'), 1200);
        $second = $this->checkout($this->reference('second'), 1200);
        $provider->completeCheckout($this->completion($provider, $first, PaymentOutcome::Succeeded, null, ['sourceId' => $token]));

        $again = $provider->completeCheckout($this->completion($provider, $second, PaymentOutcome::Succeeded, null, ['sourceId' => $token]));

        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::Malformed, $again->code);
        $this->assertSame(0, $this->timesTaken($second->reference));
    }

    /**
     * An entry without a token is refused before square is asked.
     */
    public function test_an_entry_without_a_token_is_refused_before_square_is_asked(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout($this->reference('bare'), 1200);
        $begun = $this->completion($provider, $request, PaymentOutcome::Succeeded);

        $bare = $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, false, 'Dues', ['checkout' => $begun->entry['checkout'], 'note' => 'nothing'], $begun->providerReference));

        $this->assertInstanceOf(Refusal::class, $bare);
        $this->assertSame(RefusalCode::Malformed, $bare->code);
        $this->assertSame([], $this->harness->square->requests());
    }

    /**
     * Every call that acts carries a key square takes made the same for a repeat.
     */
    public function test_every_call_that_acts_carries_a_key_square_takes_made_the_same_for_a_repeat(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout($this->reference('keys'), 1500, true);
        $completion = $this->completion($provider, $request, PaymentOutcome::Succeeded);

        $provider->completeCheckout($completion);
        $provider->completeCheckout($completion);

        $posts = array_values(array_filter($this->harness->square->requests(), static fn (Request $request): bool => $request->method() === 'POST'));
        $keys = array_map(static fn (Request $request): string => (string) ($request->data()['idempotency_key'] ?? ''), $posts);
        $this->assertCount(6, $posts, 'A customer, a payment and a card, each asked twice.');
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,45}$/', $key);
        }
        $this->assertSame(array_slice($keys, 0, 3), array_slice($keys, 3), 'The repeat is asked under the same keys.');
        $this->assertCount(3, array_unique($keys), 'Each step has a key of its own.');
        $this->assertSame([$request->reference, RecordedSquare::LOCATION, true], [$posts[1]->data()['reference_id'] ?? null, $posts[1]->data()['location_id'] ?? null, $posts[1]->data()['autocomplete'] ?? null]);
    }

    /**
     * A saved card is charged with its customer and once taken off file fails for good.
     */
    public function test_a_saved_card_is_charged_with_its_customer_and_once_taken_off_file_fails_for_good(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout($this->reference('card'), 0, true);
        $saved = $provider->completeCheckout($this->completion($provider, $request, PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        [$customer, $card] = explode('|', $saved->savedMethod->token);

        $charge = $provider->chargeSavedMethod(new PaymentChargeRequest($this->reference('renewal'), $this->reference('key-renewal'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));
        $removed = $provider->removeMethod($saved->savedMethod->token);
        $afterReference = $this->reference('after');
        $after = $provider->chargeSavedMethod(new PaymentChargeRequest($afterReference, $this->reference('key-after'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));

        $this->assertSame(['Visa', '1111', 11], [$saved->savedMethod->brand, $saved->savedMethod->lastFour, $saved->savedMethod->expiryMonth]);
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $payment = $this->harness->square->requestsTo('POST', 'payments')[0]->data();
        $this->assertSame([$card, $customer], [$payment['source_id'] ?? null, $payment['customer_id'] ?? null]);
        $this->assertTrue($removed);
        $this->assertFalse($this->harness->square->cards[$card]['enabled']);
        $this->assertInstanceOf(PaymentCharge::class, $after);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$after->outcome, $after->failureReason], 'A card taken off file is charged no more, and fails for good.');
        $read = $provider->readCharge($afterReference);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$read->outcome, $read->failureReason], 'The failure is kept under its reference.');
    }

    /**
     * A token this provider did not give fails for good without asking square.
     */
    public function test_a_token_this_provider_did_not_give_fails_for_good_without_asking_square(): void
    {
        $provider = $this->harness->provider();
        $request = new PaymentChargeRequest($this->reference('foreign'), $this->reference('key-foreign'), 'pm_another_company_s_token', new Money(4500, 'USD'), 'Renewal');

        $charge = $provider->chargeSavedMethod($request);
        $again = $provider->chargeSavedMethod($request);
        $read = $provider->readCharge($request->reference);

        foreach ([$charge, $again, $read] as $answer) {
            $this->assertInstanceOf(PaymentCharge::class, $answer);
            $this->assertSame([$request->reference, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, null], [$answer->reference, $answer->outcome, $answer->failureReason, $answer->providerReference]);
        }
        $this->assertSame([], $this->harness->square->requests());
    }

    /**
     * A refund of a payment square does not have is not found.
     */
    public function test_a_refund_of_a_payment_square_does_not_have_is_not_found(): void
    {
        $reference = $this->reference('refund');
        $refund = $this->harness->provider()->refund(new PaymentRefundRequest($reference, 'key-'.$reference, $this->reference('charge'), 'PAYNOSUCHPAYMENT', new Money(500, 'USD'), new Money(500, 'USD')));

        $this->assertInstanceOf(Refusal::class, $refund);
        $this->assertSame(RefusalCode::NotFound, $refund->code);
    }

    /**
     * A pending refund asked again is answered as square now has it.
     */
    public function test_a_pending_refund_asked_again_is_answered_as_square_now_has_it(): void
    {
        $provider = $this->harness->provider();
        $made = $provider->completeCheckout($this->completion($provider, $this->checkout($this->reference('settles'), 1800), PaymentOutcome::Succeeded, null, $this->refundsEnd(PaymentOutcome::Pending, null)));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $reference = $this->reference('refund-settles');
        $request = new PaymentRefundRequest($reference, 'key-'.$reference, $made->charge->reference, $made->charge->providerReference, new Money(1800, 'USD'), new Money(1800, 'USD'));

        $first = $provider->refund($request);
        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertNotNull($first->providerReference);
        $this->harness->clock->advance(600);
        $this->harness->square->settleRefund($first->providerReference, 'COMPLETED');
        $again = $provider->refund($request);

        $this->assertSame(PaymentOutcome::Pending, $first->outcome);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([PaymentOutcome::Succeeded, $first->providerReference, $reference], [$again->outcome, $again->providerReference, $again->reference]);
        $this->assertSame(1, $this->timesGivenBack($reference));
    }

    /**
     * An answer that cannot say whether square acted is thrown for a call that acts and refused for a read.
     */
    public function test_an_answer_that_cannot_say_whether_square_acted_is_thrown_for_a_call_that_acts_and_refused_for_a_read(): void
    {
        $provider = $this->harness->provider();
        $request = new PaymentChargeRequest($this->reference('unknown'), $this->reference('key-unknown'), 'CUSTKNOWN|ccof:KNOWN', new Money(100, 'USD'), 'Dues');
        $refundReference = $this->reference('refund-unknown');
        $this->harness->square->failing = true;

        $read = $provider->readCharge($request->reference);
        $thrown = [];
        foreach ([
            'charge' => static fn (): mixed => $provider->chargeSavedMethod($request),
            'refund' => static fn (): mixed => $provider->refund(new PaymentRefundRequest($refundReference, 'key-'.$refundReference, $request->reference, 'PAYKNOWN', new Money(100, 'USD'), new Money(100, 'USD'))),
            'remove' => static fn (): mixed => $provider->removeMethod('CUSTKNOWN|ccof:KNOWN'),
        ] as $call => $act) {
            try {
                $act();
            } catch (ProviderFailure $failure) {
                $thrown[$call] = $failure->getMessage();
            }
        }

        $this->assertInstanceOf(Refusal::class, $read);
        $this->assertSame(RefusalCode::Unavailable, $read->code, 'A read that cannot be answered did nothing.');
        $this->assertSame(['charge', 'refund', 'remove'], array_keys($thrown), 'A call that acts is never answered as not done when Square may have acted.');
        $this->assertStringNotContainsString(RecordedSquare::TOKEN, implode(' ', $thrown));
        $this->assertStringNotContainsString('INTERNAL_SERVER_ERROR', implode(' ', $thrown), 'Nothing of Square\'s body is carried.');
    }

    /**
     * Settings that are not complete and square over its limit are unavailable.
     */
    public function test_settings_that_are_not_complete_and_square_over_its_limit_are_unavailable(): void
    {
        $request = new PaymentChargeRequest($this->reference('unset'), $this->reference('key-unset'), 'CUST1|ccof:1', new Money(100, 'USD'), 'Dues');

        $unset = $this->harness->provider(['accessToken' => null])->chargeSavedMethod($request);
        $mixed = $this->harness->provider(['sandbox' => true])->chargeSavedMethod($request);
        $this->assertSame([], $this->harness->square->requests(), 'Nothing is asked with settings that are not complete.');
        $this->harness->square->overLimit = true;
        $limited = $this->harness->provider()->chargeSavedMethod($request);
        $test = $this->harness->provider(['locationId' => null])->selfTest();

        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertInstanceOf(Refusal::class, $mixed);
        $this->assertInstanceOf(Refusal::class, $limited);
        $this->assertSame([RefusalCode::Unavailable, RefusalCode::Unavailable, RefusalCode::Unavailable], [$unset->code, $mixed->code, $limited->code]);
        $this->assertSame(['accessToken', 'sandbox'], [array_key_first($unset->fields), array_key_first($mixed->fields)]);
        $this->assertStringNotContainsString(RecordedSquare::TOKEN, $unset->message.$unset->devMessage.$limited->message);
        $this->assertFalse($test->passed);
    }

    /**
     * Its own test names the location it reaches.
     */
    public function test_its_own_test_names_the_location_it_reaches(): void
    {
        $outcome = $this->harness->provider()->selfTest();
        $refused = $this->harness->provider(['accessToken' => 'EAAAnotTheAccountsTokenAtAll0000000'])->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertStringContainsString('Online', $outcome->detail);
        $this->assertFalse($refused->passed);
        $this->assertStringContainsString('UNAUTHORIZED', $refused->detail);
        $this->assertSame([SquareApi::ADDRESS.'locations/'.RecordedSquare::LOCATION], array_map(static fn (Request $request): string => $request->url(), array_slice($this->harness->square->requests(), 0, 1)));
    }

    /**
     * The provider, as the registry makes it, over the test's one recorded Square.
     */
    #[\Override]
    protected function provider(): PaymentProvider
    {
        return $this->harness->provider();
    }

    /**
     * What its manifest declares.
     *
     * @return list<PaymentProviderAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [
            PaymentProviderAbility::ChargesSavedMethod,
            PaymentProviderAbility::RefundsInPart,
            PaymentProviderAbility::ReportsSettlements,
            PaymentProviderAbility::ReportsDisputes,
            PaymentProviderAbility::UpdatesExpiredCards,
            PaymentProviderAbility::ReportsOutsidePayments,
        ];
    }

    /**
     * It shows Square's own fields.
     */
    #[\Override]
    protected function presents(): PaymentPresentationKind
    {
        return PaymentPresentationKind::Fields;
    }

    /**
     * What the provider's script hands back: the single-use token Square's fields give, one of the
     * recorded account's that ends as asked, and the checkout's id as its settings carry it.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        $word = $reason->value ?? ($outcome === PaymentOutcome::Pending ? 'pending' : 'ok');

        return ['sourceId' => 'cnon:'.$word.'-'.bin2hex(random_bytes(6)), 'checkout' => $start->presentation->settings['checkout'] ?? null];
    }

    /**
     * A token whose payment completes and whose refunds end as asked.
     *
     * @param  PaymentOutcome  $outcome  How a refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        $word = $reason->value ?? ($outcome === PaymentOutcome::Pending ? 'pending' : 'ok');

        return ['sourceId' => 'cnon:refunds_'.$word.'-'.bin2hex(random_bytes(6))];
    }

    /**
     * A token whose saved card's later payments end as asked.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        $word = $reason->value ?? ($outcome === PaymentOutcome::Pending ? 'pending' : 'ok');

        return ['sourceId' => 'cnon:later_'.$word.'-'.bin2hex(random_bytes(6))];
    }

    /**
     * What the recorded Square took under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->harness->square->timesTaken($reference);
    }

    /**
     * Square's notification that a payment was updated, as it posts it, of the payment as the recorded
     * Square holds it.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $payment = $this->harness->square->payments[(string) $charge->providerReference];

        return SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', $payment, 'event-'.hash('crc32b', $callId), $at->modify('-5 seconds')), $at);
    }

    /**
     * It holds nothing without taking it, so it takes nothing it held.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return 0;
    }

    /**
     * What the recorded Square gave back under a refund's reference.
     *
     * @param  string  $reference  The refund's reference.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return $this->harness->square->timesGivenBack($reference);
    }

    /**
     * It ends no subscription, so it names none.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return null;
    }

    /**
     * Square signs every notification, so a report is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }
}
