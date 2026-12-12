<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentStatus;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalTranslation;

/**
 * A capture the card's bank turned down (docs/design.md PAY-21, R183): PayPal answers the order
 * `COMPLETED` with its capture `DECLINED` and the bank's code in the capture's processor response, and the
 * reason is read from that code, so a card that is expired, stolen or closed asks the member for another
 * method at once and only a card that may say yes later is tried again. A code PayPal does not document,
 * and a decline that names none, ask for another method, and so does an advice code that says to stop or
 * to get the card's new details.
 */
final class PayPalDeclineTest extends TestCase
{
    private PayPalHarness $harness;

    /**
     * Everything a test is given, fresh.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new PayPalHarness;
    }

    /**
     * Each class of the bank's codes is its reason and every other code asks for another method.
     */
    public function test_each_class_of_the_bank_s_codes_is_its_reason_and_every_other_code_asks_for_another_method(): void
    {
        $classes = [
            PaymentFailureReason::TryAgainLater->value => PayPalTranslation::DECLINE_TRY_AGAIN_LATER,
            PaymentFailureReason::ProviderFault->value => PayPalTranslation::DECLINE_PROVIDER_FAULT,
            PaymentFailureReason::PayerMustAct->value => PayPalTranslation::DECLINE_PAYER_MUST_ACT,
            PaymentFailureReason::NeverWorks->value => ['0500', '0390', '1330', '5100', '5140', '5150', '5180', '9500', '9520', '9540', 'PP06', 'PPAB', 'ZZZZ'],
        ];

        foreach ($classes as $reason => $codes) {
            foreach ($codes as $code) {
                $this->assertSame($reason, PayPalTranslation::declineReason(['status' => 'DECLINED', 'processor_response' => ['response_code' => $code]])->value, $code);
            }
        }
        $all = [...PayPalTranslation::DECLINE_TRY_AGAIN_LATER, ...PayPalTranslation::DECLINE_PROVIDER_FAULT, ...PayPalTranslation::DECLINE_PAYER_MUST_ACT];
        $this->assertSame(count($all), count(array_unique($all)), 'Each code has one reason.');
        $this->assertSame(PaymentFailureReason::NeverWorks, PayPalTranslation::declineReason(['status' => 'DECLINED']), 'A decline that names no code asks for another method.');
        $this->assertSame(PaymentFailureReason::NeverWorks, PayPalTranslation::declineReason(['status' => 'DECLINED', 'processor_response' => ['response_code' => '5120', 'payment_advice_code' => '21']]), 'An advice to stop charging the card wins.');
        $this->assertSame(PaymentFailureReason::PayerMustAct, PayPalTranslation::declineReason(['status' => 'DECLINED', 'processor_response' => ['response_code' => '5120', 'payment_advice_code' => '01']]), 'An advice to get the card\'s new details wins.');
        $this->assertSame(PaymentFailureReason::TryAgainLater, PayPalTranslation::declineReason(['status' => 'DECLINED', 'processor_response' => ['response_code' => '5120', 'payment_advice_code' => '02']]));
    }

    /**
     * A card declined at the checkout fails with the reason of its code and the code in its detail.
     */
    public function test_a_card_declined_at_the_checkout_fails_with_the_reason_of_its_code_and_the_code_in_its_detail(): void
    {
        $cases = [
            '5120' => PaymentFailureReason::TryAgainLater,
            '0500' => PaymentFailureReason::NeverWorks,
            '9520' => PaymentFailureReason::NeverWorks,
            '5400' => PaymentFailureReason::PayerMustAct,
            '8000' => PaymentFailureReason::ProviderFault,
        ];
        foreach ($cases as $code => $reason) {
            $plugin = $this->harness->plugin();
            $request = new PaymentCheckoutRequest('decline-'.$code.'-0001', 'key-decline-'.$code.'-0001', new Money(2500, 'USD'), false, 'Monthly dues', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'Zq3x9KfT2mWbN8vRpL4s');
            $start = $plugin->createCheckout($request);
            $this->assertInstanceOf(PaymentCheckout::class, $start);
            $card = (string) $start->presentation->settings['card'];
            $this->harness->paypal->approve($card);
            $this->harness->paypal->endWith($card, 'DECLINED', null, (string) $code);

            $outcome = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, 'complete-'.$request->referenceId, $request->amount, false, $request->description, ['checkout' => (string) $start->providerReference, 'orderId' => $card], $start->providerReference));
            $read = $plugin->getCharge($request->referenceId);

            $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome, (string) $code);
            $this->assertSame([PaymentStatus::Failed, $reason, 'DECLINED '.$code], [$outcome->charge?->outcome, $outcome->charge?->failureReason, $outcome->charge?->detail], (string) $code);
            $this->assertInstanceOf(PaymentCharge::class, $read);
            $this->assertSame($reason, $read->failureReason, 'A read answers the same reason.');
            $this->assertSame(0, $this->harness->paypal->timesTaken($request->referenceId));
        }
    }

    /**
     * A saved card that expired or was reported stolen is not tried again and one short of funds is.
     */
    public function test_a_saved_card_that_expired_or_was_reported_stolen_is_not_tried_again_and_one_short_of_funds_is(): void
    {
        $cases = ['5400' => PaymentFailureReason::PayerMustAct, '9520' => PaymentFailureReason::NeverWorks, '5120' => PaymentFailureReason::TryAgainLater];
        foreach ($cases as $code => $reason) {
            $plugin = $this->harness->plugin();
            $save = new PaymentCheckoutRequest('decline-save-'.$code, 'key-decline-save-'.$code, new Money(0, 'USD'), true, 'A card to save', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'Zq3x9KfT2mWbN8vRpL4s');
            $start = $plugin->createCheckout($save);
            $this->assertInstanceOf(PaymentCheckout::class, $start);
            $card = (string) $start->presentation->settings['card'];
            $this->harness->paypal->approve($card);
            $this->harness->paypal->nextMethodChargesEndWith('DECLINED', null, (string) $code);
            $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($save->referenceId, 'complete-'.$save->referenceId, $save->amount, true, $save->description, ['checkout' => (string) $start->providerReference, 'setupToken' => $card], $start->providerReference));
            $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);

            $charge = $plugin->chargePaymentMethod(new PaymentChargeRequest('decline-renewal-'.$code, 'key-decline-renewal-'.$code, (string) $saved->savedMethod?->token, new Money(4500, 'USD'), 'Monthly dues'));

            $this->assertInstanceOf(PaymentCharge::class, $charge);
            $this->assertSame([PaymentStatus::Failed, $reason], [$charge->outcome, $charge->failureReason], (string) $code);
        }
    }
}
