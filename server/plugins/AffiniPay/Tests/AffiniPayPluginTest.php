<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentAuthorization;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SavedMethodListing;
use App\Contracts\Capabilities\WebhookResult;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Plugins\AffiniPay\AffiniPayPlugin;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;

/**
 * Card payments through the AffiniPay gateway (docs/design.md section 8.2, PAY-1, PAY-2, PAY-16) pass the
 * `paymentInterface` conformance suite with the abilities its manifest declares, against the gateway as
 * its reference documents it: a checkout completes only as it was begun, from its own entry; a one-time
 * token from the hosted fields is charged, or saved as a card and the card charged; every charge and
 * refund carries the system's own id as its `source_id`, and a repeat reads by it first; a declined
 * charge is failed with the reason its code gives; a call that acts and whose answer cannot be read is a
 * fault, never a refusal; and nothing the gateway did not decline is ever recorded as failed.
 */
final class AffiniPayPluginTest extends PaymentInterfaceConformance
{
    /** The plugin's world, fresh for each test. */
    private AffiniPayHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new AffiniPayHarness;
    }

    /**
     * Its manifest fits the contracts and names the hosts its checkout needs.
     */
    public function test_its_manifest_fits_the_contracts_and_names_the_hosts_its_checkout_needs(): void
    {
        $manifest = AffiniPayHarness::manifest();

        $this->assertSame([Capability::PaymentInterface, AffiniPayPlugin::class], [$manifest->capability, $manifest->class]);
        $this->assertSame([PaymentPresentationType::Fields, 'checkout.js'], [$manifest->presents, $manifest->checkoutScript]);
        $this->assertFileExists(dirname(__DIR__).'/checkout.js');
        $this->assertEquals(AffiniPayPlugin::checkoutHosts(), $manifest->checkoutHosts, 'A checkout allows the hosts the manifest names, and no more.');
        $this->assertSame(['api.affinipay.com'], $manifest->checkoutHosts->connectHosts, 'The fields call the gateway\'s API at one host alone.');
        $this->assertTrue($manifest->declares(WebhookReceiverAbility::VerifiesWithSender), 'Its events are signed by nothing, so each is proven by asking the gateway.');
        $this->assertFalse($manifest->declares(PaymentAbility::ListsSavedMethods), 'Adopting the saved cards waits for the proof (MIG-10, MIG-12).');
        $this->assertNotInstanceOf(SavedMethodListing::class, $this->plugin());
        $this->assertFalse($manifest->declares(PaymentAbility::AuthorizesWithoutCapture), 'The gateway takes the whole of a hold and never less, so it does not hold.');
        $this->assertNotInstanceOf(PaymentAuthorization::class, $this->plugin());
        $this->assertSame(['Illuminate\Http\Client\Factory', 'Psr\Clock\ClockInterface', 'Psr\Log\LoggerInterface'], $manifest->services, 'It is handed no taker of reports: it answers them.');
        $this->assertTrue($manifest->setting('secretKey')?->secret);
        $this->assertFalse($manifest->setting('publicKey')?->secret);
    }

    /**
     * A checkout shows the hosted fields with the public key and its own id and never the secret one.
     */
    public function test_a_checkout_shows_the_hosted_fields_with_the_public_key_and_its_own_id_and_never_the_secret_one(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('fields'), 2500, true);

        $start = $plugin->createCheckout($request);
        $again = $plugin->createCheckout($request);

        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->assertInstanceOf(PaymentCheckout::class, $again);
        $this->assertNotNull($start->providerReference);
        $this->assertSame([AffiniPayPlugin::FIELDS_SCRIPT], $start->presentation->scripts);
        $this->assertSame(['publicKey' => RecordedGateway::PUBLIC_KEY, 'saveMethod' => true, 'checkout' => $start->providerReference], $start->presentation->settings);
        $this->assertSame($start->providerReference, $again->providerReference, 'The same checkout begun again keeps its id.');
        $this->assertStringNotContainsString(RecordedGateway::SECRET_KEY, (string) json_encode($start));
        $this->assertSame([], $this->harness->gateway->requests(), 'Beginning a checkout asks the gateway nothing.');
    }

    /**
     * A checkout's id is never read as a card's number, however the digest of its reference falls: over
     * many references, each is begun, and its id holds no digit.
     */
    public function test_a_checkout_s_id_is_never_read_as_a_card_number_over_many_references(): void
    {
        $plugin = $this->plugin();

        foreach (range(1, 30000) as $count) {
            $start = $plugin->createCheckout($this->checkout('many-checkouts-'.$count, 2500, $count % 2 === 0));

            $this->assertInstanceOf(PaymentCheckout::class, $start);
            $this->assertMatchesRegularExpression('/^co_[a-p]{32}$/', (string) $start->providerReference);
        }
    }

    /**
     * Without the public key no checkout is begun.
     */
    public function test_without_the_public_key_no_checkout_is_begun(): void
    {
        $start = $this->harness->plugin(['publicKey' => null])->createCheckout($this->checkout($this->reference('nokey'), 2500));

        $this->assertInstanceOf(Refusal::class, $start);
        $this->assertSame(RefusalCode::Unavailable, $start->code);
        $this->assertStringContainsString('public key', $start->message);
    }

    /**
     * A checkout begun for another amount or saving completes nothing.
     */
    public function test_a_checkout_begun_for_another_amount_or_saving_completes_nothing(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('otherwise'), 2500);
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $entry = ['token' => $this->harness->gateway->issueToken(), 'checkout' => $start->providerReference];

        $dearer = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, new Money(9900, self::CURRENCY), false, 'Dues', $entry, $start->providerReference));
        $saving = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, true, 'Dues', $entry, $start->providerReference));
        $unnamed = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, false, 'Dues', ['token' => $entry['token']], $start->providerReference));

        foreach ([$dearer, $saving, $unnamed] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        }
        $this->assertSame([], $this->harness->gateway->requests(), 'A completion it refuses asks the gateway nothing.');
    }

    /**
     * A charge carries the system's own id and no card and is made with the secret key.
     */
    public function test_a_charge_carries_the_system_s_own_id_and_no_card_and_is_made_with_the_secret_key(): void
    {
        $reference = $this->reference('sent');

        $this->complete($reference, 2500, false, $this->harness->gateway->issueToken());

        $posts = $this->harness->gateway->requestsTo('POST', '/v1/charges');
        $this->assertCount(1, $posts);
        $sent = $posts[0]->data();
        $this->assertSame([$reference, 2500, true, ['systemReference' => $reference]], [$sent['source_id'], $sent['amount'], $sent['auto_capture'], $sent['data']]);
        $this->assertTrue($posts[0]->hasHeader('Authorization', 'Basic '.base64_encode(RecordedGateway::SECRET_KEY.':')));
        foreach ($this->harness->gateway->requests() as $request) {
            $this->assertDoesNotMatchRegularExpression('/\d{12,19}/', $request->body().$request->url(), 'No card number is ever sent from here (PAY-1).');
            $this->assertArrayNotHasKey('exp_month', $request->data(), 'No card\'s expiry is sent from here.');
        }
    }

    /**
     * A repeat reads by the system's own id and posts no second charge.
     */
    public function test_a_repeat_reads_by_the_system_s_own_id_and_posts_no_second_charge(): void
    {
        $reference = $this->reference('again');
        $token = $this->harness->gateway->issueToken();

        $first = $this->complete($reference, 2500, false, $token);
        $again = $this->complete($reference, 2500, false, $token);

        $this->assertSame($first->charge?->providerReference, $again->charge?->providerReference);
        $this->assertSame(PaymentOutcome::Succeeded, $again->charge?->outcome, 'The token was used by the first; the repeat finds that charge and is never read as a decline.');
        $this->assertCount(1, $this->harness->gateway->requestsTo('POST', '/v1/charges'));
        $this->assertCount(2, $this->harness->gateway->requestsTo('GET', '/v1/transactions/source-id'));
    }

    /**
     * A one time token used for another checkout is an entry that cannot be read and never a failed payment.
     */
    public function test_a_one_time_token_used_for_another_checkout_is_an_entry_that_cannot_be_read_and_never_a_failed_payment(): void
    {
        $token = $this->harness->gateway->issueToken();
        $this->complete($this->reference('first'), 2500, false, $token);
        $other = $this->reference('second');

        $result = $this->harness->complete($other, 2500, false, $token);

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::InvalidArgument, $result->code);
        $this->assertNull($this->harness->gateway->transactionBySource($other));
        $this->assertSame(0, $this->harness->gateway->timesTaken($other));
    }

    /**
     * An entry with no token is refused without calling the gateway.
     */
    public function test_an_entry_with_no_token_is_refused_without_calling_the_gateway(): void
    {
        $result = $this->harness->complete($this->reference('empty'), 2500, false, 'not a token!');

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::InvalidArgument, $result->code);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * A charge the gateway says was made already is read again and not made twice.
     */
    public function test_a_charge_the_gateway_says_was_made_already_is_read_again_and_not_made_twice(): void
    {
        $reference = $this->reference('exists');
        $first = $this->complete($reference, 2500, false, $this->harness->gateway->issueToken());
        $this->harness->gateway->sourceReadsMissed = 1;

        $again = $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $this->harness->gateway->issueToken(), new Money(2500, self::CURRENCY), 'Dues'));

        $this->assertInstanceOf(PaymentCharge::class, $again);
        $this->assertSame($first->charge?->providerReference, $again->providerReference);
        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A gateway that fails a read or refuses the key is unavailable and nothing is recorded as failed.
     */
    public function test_a_gateway_that_fails_a_read_or_refuses_the_key_is_unavailable_and_nothing_is_recorded_as_failed(): void
    {
        $this->harness->gateway->failing = true;
        $failing = $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($this->reference('fails'), $this->reference('key-fails'), 'card_abc', new Money(100, self::CURRENCY), 'Dues'));
        $this->harness->gateway->failing = false;
        $refused = $this->harness->plugin(['secretKey' => 'sk_test_another_key_of_its_form'])->getCharge($this->reference('key'));

        $this->assertInstanceOf(Refusal::class, $failing);
        $this->assertSame(RefusalCode::Unavailable, $failing->code);
        $this->assertSame([], $this->harness->gateway->requestsTo('POST', '/v1/charges'), 'The read failed, so nothing was asked to act.');
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('The payment gateway did not accept the secret key.', $refused->message);
        $this->assertStringNotContainsString('sk_test_another_key_of_its_form', $refused->message.$refused->devMessage);
    }

    /**
     * A charge the gateway refuses before acting did nothing and one it fails has an outcome not known.
     */
    public function test_a_charge_the_gateway_refuses_before_acting_did_nothing_and_one_it_fails_has_an_outcome_not_known(): void
    {
        $token = $this->complete($this->reference('card'), 0, true, $this->harness->gateway->issueToken())->savedMethod?->token;
        $this->assertNotNull($token);
        $this->harness->gateway->failNext('POST /v1/charges', 422, 'invalid_data');
        $refusedReference = $this->reference('refused');

        $refused = $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($refusedReference, 'key-'.$refusedReference, $token, new Money(100, self::CURRENCY), 'Dues'));
        $this->harness->gateway->writesAnswered = 500;

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame(0, $this->harness->gateway->timesTaken($refusedReference));
        try {
            $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($this->reference('unknown'), $this->reference('key-unknown'), $token, new Money(100, self::CURRENCY), 'Dues'));
            $this->fail('A charge the gateway answers with its own failure has an outcome not known, and is never a refusal.');
        } catch (PluginFailure $failure) {
            $this->assertStringNotContainsString($token, $failure->getMessage());
            $this->assertStringNotContainsString(RecordedGateway::SECRET_KEY, $failure->getMessage());
        }
    }

    /**
     * A refusal at 400 to 499 that is not one the gateway gives before acting has an outcome not known.
     */
    public function test_a_refusal_at_400_to_499_that_is_not_one_the_gateway_gives_before_acting_has_an_outcome_not_known(): void
    {
        $token = $this->complete($this->reference('card'), 0, true, $this->harness->gateway->issueToken())->savedMethod?->token;
        $this->assertNotNull($token);
        $faults = 0;

        foreach ([[403, null], [400, null], [429, null], [429, 'rate_limited']] as [$status, $code]) {
            $this->harness->gateway->failNext('POST /v1/charges', $status, $code);
            $reference = $this->reference('proxy');
            try {
                $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(100, self::CURRENCY), 'Dues'));
            } catch (PluginFailure) {
                $faults++;
            }
        }

        $this->assertSame(4, $faults, 'Nobody can tell a proxy\'s refusal from the gateway\'s having acted, so none is read as nothing done.');
    }

    /**
     * A charge the gateway says exists while a second read misses it has an outcome not known.
     */
    public function test_a_charge_the_gateway_says_exists_while_a_second_read_misses_it_has_an_outcome_not_known(): void
    {
        $reference = $this->reference('exists-missed');
        $this->complete($reference, 2500, false, $this->harness->gateway->issueToken());
        $this->harness->gateway->sourceReadsMissed = 2;

        try {
            $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $this->harness->gateway->issueToken(), new Money(2500, self::CURRENCY), 'Dues'));
            $this->fail('The gateway holds a charge under the id, so the call is never answered as nothing done.');
        } catch (PluginFailure) {
        }

        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A refund the gateway says exists while a second read misses it has an outcome not known.
     */
    public function test_a_refund_the_gateway_says_exists_while_a_second_read_misses_it_has_an_outcome_not_known(): void
    {
        $charge = $this->complete($this->reference('refund-missed'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($charge);
        $request = $this->refundRequest($charge, 600);
        $this->assertInstanceOf(PaymentRefund::class, $this->plugin()->refund($request));
        $this->harness->gateway->sourceReadsMissed = 2;

        try {
            $this->plugin()->refund($request);
            $this->fail('The gateway holds a refund under the id, so the call is never answered as nothing done.');
        } catch (PluginFailure) {
        }

        $this->assertSame(1, $this->harness->gateway->timesGivenBack($request->referenceId));
    }

    /**
     * A card saved whose charge was not answered is charged once by the repeat.
     */
    public function test_a_card_saved_whose_charge_was_not_answered_is_charged_once_by_the_repeat(): void
    {
        foreach (['lost' => [null, null, PluginTimedOut::class], 'refused by a proxy' => [429, null, PluginFailure::class]] as $stem => [$status, $code, $thrown]) {
            $reference = $this->reference(str_replace(' ', '-', $stem));
            $token = $this->harness->gateway->issueToken();
            $held = $this->harness->gateway->cardsHeld();
            $this->harness->gateway->failNext('POST /v1/charges', $status, $code);

            try {
                $this->harness->complete($reference, 2500, true, $token);
                $this->fail("A card saved whose charge was {$stem} leaves the outcome not known.");
            } catch (PluginFailure|PluginTimedOut $failure) {
                $this->assertInstanceOf($thrown, $failure);
            }
            $again = $this->complete($reference, 2500, true, $token);

            $this->assertSame(PaymentOutcome::Succeeded, $again->charge?->outcome);
            $this->assertNotNull($again->savedMethod, 'The repeat finds the card by the checkout\'s reference and answers it.');
            $this->assertSame(1, $this->harness->gateway->timesTaken($reference), "The card saved for a charge that was {$stem} is charged once.");
            $this->assertSame($held + 1, $this->harness->gateway->cardsHeld(), 'One card is saved for the checkout, and no second.');
        }
    }

    /**
     * A card saved for a declined charge whose deletion is refused is deleted by the repeat.
     */
    public function test_a_card_saved_for_a_declined_charge_whose_deletion_is_refused_is_deleted_by_the_repeat(): void
    {
        $reference = $this->reference('kept-card');
        $token = $this->harness->gateway->issueToken(PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater);
        $this->harness->gateway->failNext('DELETE /v1/cards/*', 422, 'invalid_data');

        try {
            $this->harness->complete($reference, 2500, true, $token);
            $this->fail('A card the gateway would not delete is never left behind in silence.');
        } catch (PluginFailure) {
        }
        $this->assertSame(1, $this->harness->gateway->cardsHeld());
        $again = $this->complete($reference, 2500, true, $token);

        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater, null], [$again->charge?->outcome, $again->charge?->failureReason, $again->savedMethod]);
        $this->assertSame(0, $this->harness->gateway->cardsHeld(), 'The repeat finds the card by the checkout\'s reference and deletes it.');
        $this->assertSame(0, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * Two completions at once of a saving checkout charge once and the second is told to wait.
     */
    public function test_two_completions_at_once_of_a_saving_checkout_charge_once_and_the_second_is_told_to_wait(): void
    {
        $reference = $this->reference('at-once');
        $token = $this->harness->gateway->issueToken();
        $second = null;
        $this->harness->gateway->duringNext('POST /v1/cards', function () use (&$second, $reference, $token): void {
            $second = $this->harness->complete($reference, 2500, true, $token);
        });

        $first = $this->complete($reference, 2500, true, $token);

        $this->assertSame(PaymentOutcome::Succeeded, $first->charge?->outcome);
        $this->assertNotNull($first->savedMethod);
        $this->assertInstanceOf(Refusal::class, $second, 'The second completion, made while the first saves the card, is never answered as an entry used.');
        $this->assertSame(RefusalCode::Unavailable, $second->code);
        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
        $this->assertSame(1, $this->harness->gateway->cardsHeld());
    }

    /**
     * Two completions at once of a checkout that only charges charge once and the second is told to wait.
     */
    public function test_two_completions_at_once_of_a_checkout_that_only_charges_charge_once_and_the_second_is_told_to_wait(): void
    {
        $reference = $this->reference('at-once-charge');
        $token = $this->harness->gateway->issueToken();
        $second = null;
        $this->harness->gateway->duringNext('POST /v1/charges', function () use (&$second, $reference, $token): void {
            $second = $this->harness->complete($reference, 2500, false, $token);
        });

        $first = $this->complete($reference, 2500, false, $token);

        $this->assertSame(PaymentOutcome::Succeeded, $first->charge?->outcome);
        $this->assertInstanceOf(Refusal::class, $second);
        $this->assertSame(RefusalCode::Unavailable, $second->code);
        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A refund or a removal the gateway fails has an outcome not known.
     */
    public function test_a_refund_or_a_removal_the_gateway_fails_has_an_outcome_not_known(): void
    {
        $charge = $this->complete($this->reference('refundable'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($charge?->providerReference);
        $this->harness->gateway->writesAnswered = 502;
        $faults = 0;

        foreach ([
            fn (): mixed => $this->plugin()->refund($this->refundRequest($charge, 1800)),
            fn (): mixed => $this->plugin()->deletePaymentMethod('card_abcdef'),
        ] as $call) {
            try {
                $call();
            } catch (PluginFailure) {
                $faults++;
            }
        }

        $this->assertSame(2, $faults);
    }

    /**
     * The gateway out of reach is a time out whose message names no key.
     */
    public function test_the_gateway_out_of_reach_is_a_time_out_whose_message_names_no_key(): void
    {
        $this->harness->gateway->unreachable = true;

        try {
            $this->plugin()->getCharge($this->reference('reach'));
            $this->fail('A gateway out of reach is a time-out.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertStringNotContainsString(RecordedGateway::SECRET_KEY, $timedOut->getMessage());
        }
    }

    /**
     * Without the secret key nothing is called.
     */
    public function test_without_the_secret_key_nothing_is_called(): void
    {
        $result = $this->harness->plugin(['secretKey' => null])->getCharge($this->reference('nokey'));

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * A card the gateway declines to save fails the checkout with its reason and takes nothing.
     */
    public function test_a_card_the_gateway_declines_to_save_fails_the_checkout_with_its_reason_and_takes_nothing(): void
    {
        $reference = $this->reference('cvv');

        $outcome = $this->complete($reference, 2500, true, $this->harness->gateway->issueToken(refusedAtSaving: 'card_cvv_incorrect'));

        $this->assertNull($outcome->savedMethod);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct], [$outcome->charge?->outcome, $outcome->charge?->failureReason]);
        $this->assertSame(0, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A card saved for a charge that is declined is deleted again.
     */
    public function test_a_card_saved_for_a_charge_that_is_declined_is_deleted_again(): void
    {
        $reference = $this->reference('declined');

        $outcome = $this->complete($reference, 2500, true, $this->harness->gateway->issueToken(PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater));

        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater, null], [$outcome->charge?->outcome, $outcome->charge?->failureReason, $outcome->savedMethod]);
        $this->assertCount(1, $this->harness->gateway->requestsTo('POST', '/v1/cards'));
        $deleted = $this->harness->gateway->requests()[count($this->harness->gateway->requests()) - 1];
        $this->assertSame('DELETE', $deleted->method());
    }

    /**
     * A saved method carries the card's hints and its id as the token.
     */
    public function test_a_saved_method_carries_the_card_s_hints_and_its_id_as_the_token(): void
    {
        $outcome = $this->complete($this->reference('hints'), 0, true, $this->harness->gateway->issueToken());

        $method = $outcome->savedMethod;
        $this->assertNotNull($method);
        $this->assertNotNull($this->harness->gateway->card($method->token));
        $this->assertSame(['VISA', '4242', 12, (int) $this->harness->clock->now()->format('Y') + 3], [$method->brand, $method->lastFour, $method->expiryMonth, $method->expiryYear]);
    }

    /**
     * A card the gateway no longer has will never work and is read so.
     */
    public function test_a_card_the_gateway_no_longer_has_will_never_work_and_is_read_so(): void
    {
        $token = $this->complete($this->reference('gone'), 0, true, $this->harness->gateway->issueToken())->savedMethod?->token;
        $this->assertNotNull($token);
        $this->plugin()->deletePaymentMethod($token);
        $reference = $this->reference('after');

        $charge = $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(100, self::CURRENCY), 'Dues'));
        $read = $this->plugin()->getCharge($reference);

        foreach ([$charge, $read] as $result) {
            $this->assertInstanceOf(PaymentCharge::class, $result);
            $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, 100], [$result->outcome, $result->failureReason, $result->amount->amount]);
        }
    }

    /**
     * A pending charge is read as succeeded once the gateway settles it.
     */
    public function test_a_pending_charge_is_read_as_succeeded_once_the_gateway_settles_it(): void
    {
        $reference = $this->reference('settles');
        $this->complete($reference, 900, false, $this->harness->gateway->issueToken(PaymentOutcome::Pending));
        $this->harness->clock->advance(3600);
        $transaction = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($transaction);
        $this->harness->gateway->change((string) $transaction['id'], ['status' => 'COMPLETED', 'completion_timestamp' => $this->harness->clock->now()->format('Y-m-d\TH:i:s.v\Z')]);

        $read = $this->plugin()->getCharge($reference);

        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame(PaymentOutcome::Succeeded, $read->outcome);
        $this->assertEquals($this->harness->clock->now(), $read->at);
    }

    /**
     * A charge and a refund name their currency, and one the account does not take is refused before anything is taken.
     */
    public function test_a_charge_and_a_refund_name_their_currency_and_one_the_account_does_not_take_is_refused_before_anything_is_taken(): void
    {
        $euro = $this->reference('euro');
        $charge = $this->complete($this->reference('dollars'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($charge);
        $this->plugin()->refund($this->refundRequest($charge, 500));

        $refused = $this->harness->complete($euro, 2500, false, $this->harness->gateway->issueToken(), 'EUR');

        $this->assertSame(['USD', 'USD'], [$this->harness->gateway->requestsTo('POST', '/v1/charges')[0]->data()['currency'] ?? null, $this->harness->gateway->requestsTo('POST', '/v1/charges/'.$charge->providerReference.'/refund')[0]->data()['currency'] ?? null]);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame(0, $this->harness->gateway->timesTaken($euro), 'A charge in a currency the account does not take takes nothing.');
        $this->assertNull($this->harness->gateway->transactionBySource($euro));
    }

    /**
     * A card account that is not the merchant's is a fault of the setup and never the card's.
     */
    public function test_a_card_account_that_is_not_the_merchant_s_is_a_fault_of_the_setup_and_never_the_card_s(): void
    {
        $token = $this->complete($this->reference('card'), 0, true, $this->harness->gateway->issueToken())->savedMethod?->token;
        $this->assertNotNull($token);
        $reference = $this->reference('wrong-account');
        $wrong = $this->harness->plugin(['accountId' => 'acct_another1']);

        $charge = $wrong->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(100, self::CURRENCY), 'Dues'));
        $test = $wrong->selfTest();

        $this->assertInstanceOf(Refusal::class, $charge, 'A wrong card account never tells a member to replace a good card.');
        $this->assertSame(RefusalCode::Unavailable, $charge->code);
        $this->assertNull($wrong->getCharge($reference));
        $this->assertNotNull($this->harness->gateway->card($token));
        $this->assertNotSame([], $this->harness->log->messages('error'));
        $this->assertFalse($test->passed, 'Its own test fails a card account the merchant does not have.');
        $this->assertStringContainsString('card account', $test->detail);
    }

    /**
     * A method that does not fit the merchant's accounts is a fault of the setup and never the card's.
     */
    public function test_a_method_that_does_not_fit_the_merchant_s_accounts_is_a_fault_of_the_setup_and_never_the_card_s(): void
    {
        $token = $this->complete($this->reference('card'), 0, true, $this->harness->gateway->issueToken())->savedMethod?->token;
        $this->assertNotNull($token);

        foreach (['no_account_for_payment_method', 'incorrect_payment_type'] as $code) {
            $this->harness->gateway->failNext('POST /v1/charges', 422, $code);
            $reference = $this->reference('setup');

            $charge = $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(100, self::CURRENCY), 'Dues'));

            $this->assertInstanceOf(Refusal::class, $charge, "{$code} is the merchant's setup, never a failed charge.");
            $this->assertSame(RefusalCode::Unavailable, $charge->code);
        }
        $this->assertCount(2, $this->harness->log->messages('error'));
    }

    /**
     * A repeat of a completed checkout answers what the first did when nothing of it is remembered.
     */
    public function test_a_repeat_of_a_completed_checkout_answers_what_the_first_did_when_nothing_of_it_is_remembered(): void
    {
        $saved = $this->reference('forgotten');
        $declined = $this->reference('forgotten-declined');
        $savedToken = $this->harness->gateway->issueToken();
        $declinedToken = $this->harness->gateway->issueToken(PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct);
        $first = $this->complete($saved, 2500, true, $savedToken);
        $firstDeclined = $this->complete($declined, 2500, true, $declinedToken);
        $this->harness->flushCache();

        $again = $this->complete($saved, 2500, true, $savedToken);
        $againDeclined = $this->complete($declined, 2500, true, $declinedToken);

        $this->assertSame([$first->charge?->providerReference, $first->savedMethod?->token], [$again->charge?->providerReference, $again->savedMethod?->token]);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct, null], [$firstDeclined->charge?->outcome, $firstDeclined->charge?->failureReason, $firstDeclined->savedMethod]);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct, null], [$againDeclined->charge?->outcome, $againDeclined->charge?->failureReason, $againDeclined->savedMethod], 'A repeat after a declined charge removed its card answers the declined charge.');
        $this->assertSame(1, $this->harness->gateway->timesTaken($saved));
        $this->assertSame(1, $this->harness->gateway->cardsHeld());
    }

    /**
     * A reference longer than the gateway keeps for a card still finds the card it saved.
     */
    public function test_a_reference_longer_than_the_gateway_keeps_for_a_card_still_finds_the_card_it_saved(): void
    {
        $reference = 'long-'.str_repeat('a', 179).AffiniPayHarness::randomPart();
        $token = $this->harness->gateway->issueToken();

        $first = $this->complete($reference, 2500, true, $token);
        $again = $this->complete($reference, 2500, true, $token);

        $this->assertSame(200, strlen($reference));
        $this->assertNotNull($first->savedMethod);
        $this->assertSame($first->savedMethod->token, $again->savedMethod?->token);
        $this->assertSame(1, $this->harness->gateway->cardsHeld());
        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * Refunds of one charge add up to no more than it took and one of a charge it lacks is not found.
     */
    public function test_refunds_of_one_charge_add_up_to_no_more_than_it_took_and_one_of_a_charge_it_lacks_is_not_found(): void
    {
        $charge = $this->complete($this->reference('charged'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($charge?->providerReference);
        $plugin = $this->plugin();
        $part = $plugin->refund($this->refundRequest($charge, 1000));

        $rest = $plugin->refund($this->refundRequest($charge, 800));
        $beyond = $plugin->refund($this->refundRequest($charge, 1));
        $missing = $plugin->refund(new PaymentRefundRequest($this->reference('missing'), $this->reference('key-missing'), $this->reference('nothing'), 'txn_nothing', new Money(1000, self::CURRENCY), $charge->amount));

        $this->assertInstanceOf(PaymentRefund::class, $part);
        $this->assertInstanceOf(PaymentRefund::class, $rest);
        $this->assertSame([PaymentOutcome::Succeeded, PaymentOutcome::Succeeded], [$part->outcome, $rest->outcome], 'A part refund after another is made while something is left.');
        $this->assertInstanceOf(PaymentRefund::class, $beyond);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$beyond->outcome, $beyond->failureReason]);
        $this->assertInstanceOf(Refusal::class, $missing);
        $this->assertSame(RefusalCode::NotFound, $missing->code);
    }

    /**
     * The gateway's script is loaded with the integrity value its hosted fields page publishes.
     */
    public function test_the_gateway_s_script_is_loaded_with_the_integrity_value_its_hosted_fields_page_publishes(): void
    {
        $start = $this->plugin()->createCheckout($this->checkout($this->reference('integrity'), 2500));

        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->assertSame([AffiniPayPlugin::FIELDS_SCRIPT => AffiniPayPlugin::FIELDS_SCRIPT_INTEGRITY], $start->presentation->integrity, 'The page runs the gateway\'s script only as the gateway published it.');
        $this->assertMatchesRegularExpression('#^sha384-[A-Za-z0-9+/]{64}\z#', AffiniPayPlugin::FIELDS_SCRIPT_INTEGRITY);
        $this->assertStringContainsString('/1.5.3/', AffiniPayPlugin::FIELDS_SCRIPT, 'The value is the one published for the version the script names.');
    }

    /**
     * A read by the system's id that an edge answers 404 is unavailable and never no charge.
     */
    public function test_a_read_by_the_system_s_id_that_an_edge_answers_404_is_unavailable_and_never_no_charge(): void
    {
        $reference = $this->reference('edge-read');
        $this->complete($reference, 2500, false, $this->harness->gateway->issueToken());
        $this->harness->gateway->failNext('GET /v1/transactions/source-id', 404, null);

        $read = $this->plugin()->getCharge($reference);

        $this->assertInstanceOf(Refusal::class, $read, 'A 404 that is not the gateway\'s own never tells the core a charge was not made.');
        $this->assertSame(RefusalCode::Unavailable, $read->code);
        $this->assertInstanceOf(PaymentCharge::class, $this->plugin()->getCharge($reference));
    }

    /**
     * A card that an edge answers 404 for is never read as gone.
     */
    public function test_a_card_that_an_edge_answers_404_for_is_never_read_as_gone(): void
    {
        $token = $this->complete($this->reference('edge-card'), 0, true, $this->harness->gateway->issueToken())->savedMethod?->token;
        $this->assertNotNull($token);
        $reference = $this->reference('edge-charge');
        $this->harness->gateway->failNext('POST /v1/charges', 404, 'resource_not_found');
        $this->harness->gateway->failNext('GET /v1/cards/*', 404, null);

        $charge = $this->plugin()->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(100, self::CURRENCY), 'Dues'));

        $this->assertInstanceOf(Refusal::class, $charge, 'A card an edge answered for is never failed for good.');
        $this->assertSame(RefusalCode::Unavailable, $charge->code);
        $this->assertNull($this->plugin()->getCharge($reference), 'Nothing is remembered as a card the gateway does not hold.');
    }

    /**
     * A refund whose answer was lost and that a read missed is found when it is asked again past what is left.
     */
    public function test_a_refund_whose_answer_was_lost_and_that_a_read_missed_is_found_when_it_is_asked_again_past_what_is_left(): void
    {
        $charge = $this->complete($this->reference('refund-lost'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($charge);
        $request = $this->refundRequest($charge, 1800);
        $this->harness->gateway->failNext('POST /v1/charges/*/refund');
        try {
            $this->plugin()->refund($request);
            $this->fail('A refund whose answer was lost has an outcome not known.');
        } catch (PluginTimedOut) {
        }
        $this->harness->gateway->sourceReadsMissed = 1;
        $this->harness->gateway->failNext('POST /v1/charges/*/refund', 422, 'refund_exceeds_transaction');

        $again = $this->plugin()->refund($request);

        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame(PaymentOutcome::Succeeded, $again->outcome, 'A refund that went back is never recorded as failed.');
        $this->assertNotNull($again->providerReference);
        $this->assertSame(1, $this->harness->gateway->timesGivenBack($request->referenceId));
    }

    /**
     * A used token on a repeat whose read missed is read again and answers the charge it made.
     */
    public function test_a_used_token_on_a_repeat_whose_read_missed_is_read_again_and_answers_the_charge_it_made(): void
    {
        $reference = $this->reference('token-used');
        $token = $this->harness->gateway->issueToken();
        $this->harness->gateway->failNext('POST /v1/charges');
        try {
            $this->harness->complete($reference, 2500, false, $token);
            $this->fail('A charge whose answer was lost has an outcome not known.');
        } catch (PluginTimedOut) {
        }
        $this->harness->clock->advance(61);
        $this->harness->gateway->sourceReadsMissed = 1;
        $this->harness->gateway->failNext('POST /v1/charges', 422, 'no_payment_method');

        $again = $this->complete($reference, 2500, false, $token);

        $this->assertSame(PaymentOutcome::Succeeded, $again->charge?->outcome, 'A token used by the first call is the sign it acted, never that nothing was done.');
        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A read by the system's id that answers another transaction is nonsense and never the charge.
     */
    public function test_a_read_by_the_system_s_id_that_answers_another_transaction_is_nonsense_and_never_the_charge(): void
    {
        $other = $this->complete($this->reference('another'), 2500, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($other?->providerReference);
        $reference = $this->reference('confused');
        $this->harness->gateway->respondSourceWith($reference, $other->providerReference);

        try {
            $this->plugin()->getCharge($reference);
            $this->fail('A transaction made under another id is never recorded as this charge.');
        } catch (PluginNonsense) {
        }
        $this->assertSame(0, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A refund read by its id that gives back from another charge is nonsense.
     */
    public function test_a_refund_read_by_its_id_that_gives_back_from_another_charge_is_nonsense(): void
    {
        $first = $this->complete($this->reference('first-charge'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $second = $this->complete($this->reference('second-charge'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $request = $this->refundRequest($first, 500);
        $this->assertInstanceOf(PaymentRefund::class, $this->plugin()->refund($request));

        $this->expectException(PluginNonsense::class);

        $this->plugin()->refund(new PaymentRefundRequest($request->referenceId, $request->idempotencyKey, $second->referenceId, (string) $second->providerReference, $request->amount, $second->amount));
    }

    /**
     * A card list that ignores its filter is unavailable and never no card saved.
     */
    public function test_a_card_list_that_ignores_its_filter_is_unavailable_and_never_no_card_saved(): void
    {
        $this->complete($this->reference('listed'), 0, true, $this->harness->gateway->issueToken());
        $this->harness->gateway->cardFilterIgnored = true;
        $reference = $this->reference('unfiltered');

        $result = $this->harness->complete($reference, 2500, true, $this->harness->gateway->issueToken());

        $this->assertInstanceOf(Refusal::class, $result, 'Another checkout\'s card listed first says the filter was not applied, never that no card is saved.');
        $this->assertSame(RefusalCode::Unavailable, $result->code);
        $this->assertSame(1, $this->harness->gateway->cardsHeld(), 'No second card is saved on a list that cannot tell.');
        $this->assertSame(0, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * A transaction that names no currency or another is never recorded as charged.
     */
    public function test_a_transaction_that_names_no_currency_or_another_is_never_recorded_as_charged(): void
    {
        $faults = 0;
        foreach (['', 'EUR'] as $currency) {
            $this->harness->gateway->currencyAnswered = $currency;
            try {
                $this->harness->complete($this->reference('currency'), 2500, false, $this->harness->gateway->issueToken());
            } catch (PluginNonsense|PluginFailure) {
                $faults++;
            }
        }

        $this->assertSame(2, $faults, 'No currency is ever assumed, and one the charge was not asked in is never taken as charged.');
    }

    /**
     * A card saved whose charge is refused before acting is deleted, on the first call and on the repeat.
     */
    public function test_a_card_saved_whose_charge_is_refused_before_acting_is_deleted_on_the_first_call_and_on_the_repeat(): void
    {
        $first = $this->reference('refused-first');
        $this->harness->gateway->failNext('POST /v1/charges', 422, 'invalid_data');

        $refused = $this->harness->complete($first, 2500, true, $this->harness->gateway->issueToken());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame(0, $this->harness->gateway->cardsHeld(), 'The card saved for a charge refused before acting does not stay at the gateway.');

        $repeat = $this->reference('refused-repeat');
        $token = $this->harness->gateway->issueToken();
        $this->harness->gateway->failNext('POST /v1/charges', 429, null);
        try {
            $this->harness->complete($repeat, 2500, true, $token);
            $this->fail('A card saved whose charge a proxy refused has an outcome not known.');
        } catch (PluginFailure) {
        }
        $this->assertSame(1, $this->harness->gateway->cardsHeld());
        $this->harness->gateway->failNext('POST /v1/charges', 422, 'invalid_data');

        $again = $this->harness->complete($repeat, 2500, true, $token);

        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::Unavailable, $again->code, 'The repeat answers as the first call does.');
        $this->assertSame(0, $this->harness->gateway->cardsHeld(), 'The repeat deletes the card too, so nothing stands when it answers unavailable.');
        $this->assertSame(0, $this->harness->gateway->timesTaken($repeat));
    }

    /**
     * A card saved whose charge is refused and that cannot be deleted has an outcome not known.
     */
    public function test_a_card_saved_whose_charge_is_refused_and_that_cannot_be_deleted_has_an_outcome_not_known(): void
    {
        $reference = $this->reference('refused-kept');
        $this->harness->gateway->failNext('POST /v1/charges', 422, 'invalid_data');
        $this->harness->gateway->failNext('DELETE /v1/cards/*', 422, 'invalid_data');

        try {
            $this->harness->complete($reference, 2500, true, $this->harness->gateway->issueToken());
            $this->fail('A card left at the gateway is never answered as nothing done.');
        } catch (PluginFailure) {
        }

        $this->assertSame(1, $this->harness->gateway->cardsHeld());
    }

    /**
     * A repeat after a card the gateway declined to save answers what the first did.
     */
    public function test_a_repeat_after_a_card_the_gateway_declined_to_save_answers_what_the_first_did(): void
    {
        foreach ([2500, 0] as $amount) {
            $reference = $this->reference('declined-at-saving');
            $token = $this->harness->gateway->issueToken(refusedAtSaving: 'card_cvv_incorrect');

            $first = $this->complete($reference, $amount, true, $token);
            $this->harness->flushCache();
            $again = $this->complete($reference, $amount, true, $token);

            $this->assertEquals($first, $again, 'A repeat answers the decline the first was given, never that the entry was used.');
            $this->assertSame(PaymentFailureReason::PayerMustAct, $amount === 0 ? $again->failureReason : $again->charge?->failureReason);
            $this->assertNull($again->savedMethod);
        }
        $this->assertCount(2, $this->harness->gateway->requestsTo('POST', '/v1/cards'), 'Each repeat saves nothing.');
    }

    /**
     * A refused key and a currency the account does not take are logged as errors for an admin.
     */
    public function test_a_refused_key_and_a_currency_the_account_does_not_take_are_logged_as_errors_for_an_admin(): void
    {
        $this->harness->plugin(['secretKey' => 'sk_test_another_key_of_its_form'])->getCharge($this->reference('key'));
        $this->harness->complete($this->reference('euro'), 2500, false, $this->harness->gateway->issueToken(), 'EUR');
        $this->harness->gateway->failing = true;
        $this->plugin()->getCharge($this->reference('outage'));

        $this->assertCount(2, $this->harness->log->messages('error'), 'What lasts until an admin acts alerts an admin.');
        $this->assertCount(1, $this->harness->log->messages('warning'), 'An outage is a warning, and is retried.');
    }

    /**
     * A refund of a charge voided or failed never works and one of a charge still pending waits.
     */
    public function test_a_refund_of_a_charge_voided_or_failed_never_works_and_one_of_a_charge_still_pending_waits(): void
    {
        $voided = $this->complete($this->reference('voided'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $pending = $this->complete($this->reference('pending'), 1800, false, $this->harness->gateway->issueToken(PaymentOutcome::Pending))->charge;
        $this->assertNotNull($voided?->providerReference);
        $this->assertNotNull($pending);
        $this->harness->gateway->change($voided->providerReference, ['status' => 'VOIDED']);

        $ofVoided = $this->plugin()->refund($this->refundRequest($voided, 500));
        $ofPending = $this->plugin()->refund($this->refundRequest($pending, 500));

        $this->assertInstanceOf(PaymentRefund::class, $ofVoided);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$ofVoided->outcome, $ofVoided->failureReason], 'A refund of a charge voided at the gateway never works, and does not wait for ever.');
        $this->assertInstanceOf(Refusal::class, $ofPending);
        $this->assertSame(RefusalCode::Unavailable, $ofPending->code);
    }

    /**
     * A card save whose answer was lost is found by the repeat and no second is saved.
     */
    public function test_a_card_save_whose_answer_was_lost_is_found_by_the_repeat_and_no_second_is_saved(): void
    {
        $reference = $this->reference('save-lost');
        $token = $this->harness->gateway->issueToken();
        $this->harness->gateway->failNext('POST /v1/cards');
        try {
            $this->harness->complete($reference, 2500, true, $token);
            $this->fail('A card save whose answer was lost has an outcome not known.');
        } catch (PluginTimedOut) {
        }

        $again = $this->complete($reference, 2500, true, $token);

        $this->assertSame(PaymentOutcome::Succeeded, $again->charge?->outcome);
        $this->assertNotNull($again->savedMethod);
        $this->assertSame(1, $this->harness->gateway->cardsHeld());
        $this->assertSame(1, $this->harness->gateway->timesTaken($reference));
    }

    /**
     * Each sample call keeps nothing of a card and reports from the gateway's copy.
     */
    public function test_each_sample_call_keeps_nothing_of_a_card_and_reports_from_the_gateway_s_copy(): void
    {
        $plugin = $this->harness->plugin();
        $samples = $this->sampleCalls();

        $this->assertCount(3, $samples);
        foreach ($samples as [$call, $neverKept, $reports]) {
            $kept = $this->kept($plugin, $call);
            $this->assertFalse(PaymentCardDigits::otherText()->holds($kept->body));
            foreach ($neverKept as $text) {
                $this->assertStringContainsString($text, $call->body, 'A text never kept is one the call carries.');
                $this->assertStringNotContainsString($text, $kept->body);
            }
            $processed = $plugin->handle($kept);
            $this->assertInstanceOf(WebhookResult::class, $processed);
            $this->assertCount($reports, $processed->reports);
        }
        $updated = $plugin->handle($this->kept($plugin, $samples[1][0]));
        $this->assertInstanceOf(WebhookResult::class, $updated);
        $report = $updated->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame('1881', $report->method?->lastFour, 'A saved card\'s update reports the last four digits from the gateway\'s copy.');
        $this->assertSame(1, $this->methodsHeld());
    }

    /**
     * Its own test names the mode and says what is missing.
     */
    public function test_its_own_test_names_the_mode_and_says_what_is_missing(): void
    {
        $passed = $this->harness->plugin()->selfTest();
        $noPublicKey = $this->harness->plugin(['publicKey' => null])->selfTest();
        $noSecret = $this->harness->plugin(['secretKey' => null])->selfTest();
        $wrongKey = $this->harness->plugin(['secretKey' => 'sk_test_another_key_of_its_form'])->selfTest();

        $this->assertTrue($passed->passed, $passed->detail);
        $this->assertStringContainsString('test mode', $passed->detail);
        $this->assertTrue($noPublicKey->passed, 'Giving back a payment needs the secret key alone.');
        $this->assertStringContainsString('public key', $noPublicKey->detail, 'A missing public key is said.');
        $this->assertSame([false, 'The payment gateway\'s secret key is not set.'], [$noSecret->passed, $noSecret->detail]);
        $this->assertSame([false, 'The payment gateway did not accept the secret key.'], [$wrongKey->passed, $wrongKey->detail]);
    }

    /**
     * Its own test always says the account's mode, live, test or not said, and fails a merchant with no
     * card account.
     */
    public function test_its_own_test_always_says_the_mode_and_fails_a_merchant_with_no_card_account(): void
    {
        $this->harness->gateway->merchantChanges = ['test_mode' => false];
        $live = $this->harness->plugin()->selfTest();
        $this->harness->gateway->merchantChanges = ['test_mode' => null];
        $unsaid = $this->harness->plugin()->selfTest();
        $this->harness->gateway->merchantChanges = ['merchant_accounts' => []];
        $noAccount = $this->harness->plugin()->selfTest();

        $this->assertTrue($live->passed);
        $this->assertStringContainsString('in live mode', $live->detail);
        $this->assertTrue($unsaid->passed);
        $this->assertStringContainsString('did not say whether the account is in live or test mode', $unsaid->detail);
        $this->assertFalse($noAccount->passed);
        $this->assertStringContainsString('no card account', $noAccount->detail);
        $this->assertStringContainsString('test mode', $noAccount->detail, 'Its words give the mode even where it fails.');
    }

    /**
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function plugin(): PaymentInterface
    {
        return $this->harness->plugin();
    }

    /**
     * The abilities of its capability that its manifest declares.
     *
     * @return list<PaymentAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return array_values(array_filter(AffiniPayHarness::manifest()->abilities, static fn (mixed $ability): bool => $ability instanceof PaymentAbility));
    }

    /**
     * It shows the gateway's hosted fields.
     */
    #[\Override]
    protected function presents(): PaymentPresentationType
    {
        return PaymentPresentationType::Fields;
    }

    /**
     * What its script hands back: a one-time token for a test card whose charge ends with the outcome,
     * and the checkout's id from its settings.
     *
     * @param  PaymentCheckout  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckout $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        return ['token' => $this->harness->gateway->issueToken($outcome, $reason), 'checkout' => $start->presentation->settings['checkout'] ?? null];
    }

    /**
     * The token of a test card whose charges succeed and whose refunds end with the outcome, in place of
     * the first.
     *
     * @param  PaymentOutcome  $outcome  How the refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['token' => $this->harness->gateway->issueToken(refundOutcome: $outcome, refundReason: $reason)];
    }

    /**
     * The token of a test card whose later charges end with the outcome, in place of the first.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['token' => $this->harness->gateway->issueToken($outcome, $reason)];
    }

    /**
     * What the gateway took under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->harness->gateway->timesTaken($reference);
    }

    /**
     * It does not hold, so it takes nothing it held.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return 0;
    }

    /**
     * What the gateway gave back, or began to, under a refund's reference.
     *
     * @param  string  $reference  The refund's reference.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return $this->harness->gateway->timesGivenBack($reference);
    }

    /**
     * A charge the gateway holds that another system made on the merchant's account, carrying none of the
     * system's ids, taken whole.
     *
     * @param  int  $amount  What it took, in cents.
     */
    #[\Override]
    protected function externalCharge(int $amount): string
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', $amount, ['amount_refunded' => 0, 'method' => ['type' => 'card']]);

        return (string) $charge['id'];
    }

    /**
     * A charge the gateway made before the system, voided since or failed.
     *
     * @param  int  $amount  What it charged, in minor units.
     * @param  string  $as  `voided` or `notTaken`.
     */
    #[\Override]
    protected function chargeMadeElsewhereAs(int $amount, string $as): string
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', $amount, ['amount_refunded' => 0, 'method' => ['type' => 'card'], 'status' => $as === 'voided' ? 'VOIDED' : 'FAILED']);

        return (string) $charge['id'];
    }

    /**
     * It ends no subscriptions.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return null;
    }

    /**
     * The event the gateway keeps and posts for a charge it took.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $transaction = $this->harness->gateway->transactionBySource($charge->referenceId);
        $this->assertNotNull($transaction);
        $event = $this->harness->gateway->recordEvent($callId, 'transaction.completed', AffiniPayHarness::withMethodAsSent($transaction));

        return new IncomingWebhook((string) json_encode($event, JSON_UNESCAPED_SLASHES), 'application/json', ['user-agent' => 'Gateway-Events/1.0'], $at);
    }

    /**
     * Begin and complete a checkout with a token, which is to be answered with an outcome.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges, in cents.
     * @param  bool  $saveMethod  Whether it saves the card.
     * @param  string  $token  The one-time token.
     */
    private function complete(string $reference, int $amount, bool $saveMethod, string $token): PaymentCheckoutResult
    {
        $outcome = $this->harness->complete($reference, $amount, $saveMethod, $token);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome);

        return $outcome;
    }

    /**
     * A refund of a charge, under a reference of its own.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  int  $amount  What it gives back.
     */
    private function refundRequest(PaymentCharge $charge, int $amount): PaymentRefundRequest
    {
        $reference = $this->reference('refund');

        return new PaymentRefundRequest($reference, 'key-'.$reference, $charge->referenceId, (string) $charge->providerReference, new Money($amount, self::CURRENCY), $charge->amount);
    }

    /**
     * Make the gateway act on the next request of a call and lose its answer on the way back: the charge
     * that a checkout or a saved card makes, or the refund.
     *
     * @param  string  $call  The call: `completeCheckout`, `chargePaymentMethod` or `refund`.
     */
    #[\Override]
    protected function losesNextResponse(string $call): bool
    {
        $this->harness->gateway->failNext($call === 'refund' ? 'POST /v1/charges/*/refund' : 'POST /v1/charges');

        return true;
    }

    /**
     * The gateway signs nothing, so an event reporting a charge is proven by asking the gateway for it.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return true;
    }

    /**
     * The details of the method its event of a transaction carries, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return AffiniPayHarness::neverKept();
    }

    /**
     * Its manifest keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }

    /**
     * The other types of call the gateway posts that the plugin reports, beside the charge's: a refund of
     * the system's charge, a saved card the account updater changed, and another application's charge,
     * which reports nothing. Each with the texts of it that are never kept, and how many reports
     * processing gives of what is kept.
     *
     * @return list<array{0: IncomingWebhook, 1: list<string>, 2: int}>
     */
    #[\Override]
    protected function sampleCalls(): array
    {
        $charge = $this->complete($this->reference('sample'), 1800, false, $this->harness->gateway->issueToken())->charge;
        $this->assertNotNull($charge);
        $refund = $this->plugin()->refund($this->refundRequest($charge, 500));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $refunded = $this->harness->gateway->transactionBySource($refund->referenceId);
        $this->assertNotNull($refunded);
        $saved = $this->complete($this->reference('sample-card'), 0, true, $this->harness->gateway->issueToken())->savedMethod;
        $this->assertNotNull($saved);
        $card = $this->harness->gateway->changeCard($saved->token, ['number' => '************1881', 'exp_month' => 4]);
        $elsewhere = $this->harness->gateway->madeElsewhere('CHARGE', 4200);
        $call = fn (string $id, string $type, array $data): IncomingWebhook => new IncomingWebhook((string) json_encode($this->harness->gateway->recordEvent($id, $type, $data), JSON_UNESCAPED_SLASHES), 'application/json', ['user-agent' => 'Gateway-Events/1.0'], $this->harness->clock->now());

        return [
            [$call('evt_sample_refund', 'transaction.completed', AffiniPayHarness::withMethodAsSent($refunded)), AffiniPayHarness::neverKept(), 1],
            [$call('evt_sample_card', 'payment_method.updated', $card), ['"************1881"', 'Sample Payer', (string) $card['fingerprint']], 1],
            [$call('evt_sample_elsewhere', 'transaction.completed', AffiniPayHarness::withMethodAsSent($elsewhere)), AffiniPayHarness::neverKept(), 0],
        ];
    }

    /**
     * How many saved cards the gateway holds now.
     */
    #[\Override]
    protected function methodsHeld(): int
    {
        return $this->harness->gateway->cardsHeld();
    }
}
