<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\CompanyIdFields;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PaypalServerSdkLib\Models\AmountWithBreakdown;
use PaypalServerSdkLib\Models\CardAttributes;
use PaypalServerSdkLib\Models\CardRequest;
use PaypalServerSdkLib\Models\CardStoredCredential;
use PaypalServerSdkLib\Models\CardVerification;
use PaypalServerSdkLib\Models\CheckoutPaymentIntent;
use PaypalServerSdkLib\Models\ExperienceContextShippingPreference;
use PaypalServerSdkLib\Models\Money as PayPalMoney;
use PaypalServerSdkLib\Models\OrderCaptureRequest;
use PaypalServerSdkLib\Models\OrderCaptureRequestPaymentSource;
use PaypalServerSdkLib\Models\OrderRequest;
use PaypalServerSdkLib\Models\OrdersCardVerificationMethod;
use PaypalServerSdkLib\Models\PaymentInitiator;
use PaypalServerSdkLib\Models\PaymentSource;
use PaypalServerSdkLib\Models\PaymentTokenRequest;
use PaypalServerSdkLib\Models\PaymentTokenRequestPaymentSource;
use PaypalServerSdkLib\Models\PaypalExperienceUserAction;
use PaypalServerSdkLib\Models\PaypalPaymentTokenCustomerType;
use PaypalServerSdkLib\Models\PaypalPaymentTokenUsageType;
use PaypalServerSdkLib\Models\PaypalWallet;
use PaypalServerSdkLib\Models\PaypalWalletAttributes;
use PaypalServerSdkLib\Models\PaypalWalletContextShippingPreference;
use PaypalServerSdkLib\Models\PaypalWalletExperienceContext;
use PaypalServerSdkLib\Models\PaypalWalletStoredCredential;
use PaypalServerSdkLib\Models\PaypalWalletVaultInstruction;
use PaypalServerSdkLib\Models\PurchaseUnitRequest;
use PaypalServerSdkLib\Models\RefundRequest;
use PaypalServerSdkLib\Models\SetupTokenRequest;
use PaypalServerSdkLib\Models\SetupTokenRequestCard;
use PaypalServerSdkLib\Models\SetupTokenRequestPaymentSource;
use PaypalServerSdkLib\Models\StoredPaymentSourcePaymentType;
use PaypalServerSdkLib\Models\StoredPaymentSourceUsageType;
use PaypalServerSdkLib\Models\StoreInVaultInstruction;
use PaypalServerSdkLib\Models\UsageType;
use PaypalServerSdkLib\Models\VaultCardVerificationMethod;
use PaypalServerSdkLib\Models\VaultExperienceContext;
use PaypalServerSdkLib\Models\VaultInstructionBase;
use PaypalServerSdkLib\Models\VaultPaypalWalletRequest;
use PaypalServerSdkLib\Models\VaultTokenRequest;
use PaypalServerSdkLib\Models\VaultTokenRequestType;
use PaypalServerSdkLib\Models\VaultUserAction;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Payments through PayPal (docs/design.md section 8.2, section 8.8, PAY-54, SEC-26, D89, D277): payments
 * on PayPal's own pages or in PayPal's own card fields on the checkout page, refunds in whole or in part,
 * a payer's PayPal account or card kept in PayPal's vault and charged later with the payer away, its
 * signed notifications, and the legacy notifications of the subscriptions PayPal runs itself.
 *
 * A checkout given the addresses a payer comes back to sends the payer away (presentation `redirect`);
 * one given none shows PayPal's card fields ({@see CardFields}), which attach the card the payer types
 * to the order or the setup token made for the checkout, and hand back PayPal's id for it, which must be
 * the checkout's. Its manifest says it presents `redirect`, and the core names one presentation for each
 * plugin, so the core asks only for the first today. One that charges is an Orders v2 order,
 * `intent` CAPTURE, its one purchase unit keeping the system's reference in `custom_id`; one that only
 * saves the account is a Vault v3 setup token. Either way PayPal is given the checkout's return and cancel
 * addresses with the checkout's `state` added to their query, so the payer comes back to the frontend's
 * two fixed pages with the value that names the checkout (R247), and PayPal adds its own id for an
 * order to it as `token` (its guide to saving an account names none for a setup token). Every order or
 * token begun under a reference stays on that reference's list in the plugin's store, in the order they
 * were begun, each with the amount and the saving the checkout was begun with and a digest of its state
 * and its ways back; a new one is added and never put in an older one's place. The list is written while
 * the checkout begins, inside the operation's transaction; nothing else is ever written there, since the
 * other calls are made outside any transaction. A completion is held to the one begun last: it completes
 * only that, for what it was begun with, named by the id the beginning answered both in the completion
 * and in the payer's query, so the query a payer brings back from another checkout completes nothing. A
 * checkout begun again under the same reference, with the same state and the same ways back, goes on
 * with the last order while PayPal still has it, so a payer who turned back and tries again pays one
 * order. It is given a new one once PayPal has let the last run out, or when it is begun again with
 * another state or way back, since the last order's return carries its own state, which no longer names
 * the checkout (R247). Before anything is begun again every order on the list is read, and a new
 * beginning is refused while one of them is approved, completed or holds a capture, so a payment the
 * payer already gave is never taken a second time (R162). Completing the last order first reads every
 * other order on the list, and where one holds a capture, captured by a completion that was on its way
 * when the new one was begun, it captures nothing and answers that capture. A read of the charge and a
 * refund look at every order on the list.
 *
 * Completing reads the order first, and captures it only when it holds no capture (P2-12's rule); the
 * capture carries the completion's idempotency key as `PayPal-Request-Id`, and so do the order's creation,
 * a refund and the saving of an account, so a repeat answers what the first did and moves money once
 * (PAY-16). A charge whose answer was lost is read again by the reference ({@see readCharge()}). A refund
 * likewise looks for itself among the orders' refunds before it is asked for, and is asked for nothing
 * while no order under the charge can be shown: PayPal is then asked nothing, and an error says so, since
 * it lasts until an admin acts. A payment PayPal turned down
 * is a failed charge with its reason ({@see PayPalTranslation}), and a refund of more than is left of its
 * capture a failed refund that never works. PayPal failing, over its limit or out of reach is never a
 * failed charge. A call is refused as unavailable only when nothing was sent, or PayPal turned it away
 * with a status it documents for a call it did nothing with; an answer of a call that acts which may have
 * come after PayPal acted (PayPal failing on its side, a 409 for a request still in progress, a status or
 * a body not documented, no answer in time) throws, so the core holds its outcome as unknown and settles
 * it by reading it ({@see PayPalAnswer::notDone()}). A completion made before the payer approved is
 * refused as unavailable and leaves the order open. A refund looks for itself on the order first and is
 * asked for only once the order was read. An amount the system counts in minor units is sent in the units
 * PayPal takes, and the system's reference as PayPal can keep it ({@see PayPalValues}).
 *
 * A saved account or card is charged with the payer away by an order made with no payment source, its
 * id kept in the plugin's store under the charge's reference before anything is captured, and then
 * captured with the vault's id as its payment source and a stored credential that says the merchant
 * started it ({@see chargeSavedMethod()}): so a charge whose answer was lost is read again by its
 * reference, and a repeat reads that order first and captures it once. A method the vault no longer
 * holds, and a charge PayPal turned down, fail and are kept so under the reference. A signed notification is proven at the door
 * ({@see SignedNoticeProof}) and named by PayPal's own id for it; a legacy one is stored unproven and
 * proven by asking PayPal back ({@see LegacyConfirmation}). What each reports is answered in what
 * processing it gives ({@see ProcessedCall}), and the core takes it from there and decides what it means.
 * No card number, expiry or security code is ever asked for or passed on: the payer types those only on
 * PayPal's pages. No body of a call, no credential, no token and nothing of the payer is ever logged.
 */
final readonly class PayPalPayments implements CompanyIdFields, PaymentInterface, WebhookReceiver
{
    /** The most orders begun under one reference, past which none is begun again. */
    public const int MOST_BEGUN = 20;

    /** The fewest seconds between two errors about a legacy notification of PayPal's other environment. */
    public const int ENVIRONMENT_ERROR_EVERY_SECONDS = 3_600;

    /** The longest description PayPal shows for a purchase. */
    private const int DESCRIPTION_MAX_LENGTH = 127;

    /**
     * The hosts of PayPal's pages a payer is sent to, live and sandbox: the manifest's `redirectHosts`,
     * which the guard holds a checkout's address to as well. An order's approval page is on the `www`
     * hosts, and so is a setup token's in the sandbox's answers, though PayPal's guide to saving an account
     * shows it on `sandbox.paypal.com`; that host and its live twin are taken alike.
     */
    public const array PAYER_HOSTS = ['www.paypal.com', 'www.sandbox.paypal.com', 'paypal.com', 'sandbox.paypal.com'];

    /** The order statuses in which the payer has not yet approved the payment. */
    private const array NOT_APPROVED = ['CREATED', 'PAYER_ACTION_REQUIRED', 'SAVED'];

    /**
     * @param  PluginContext  $context  Its settings, its store and its memory.
     * @param  PayPalApi  $api  PayPal's REST API.
     * @param  SignedNoticeProof  $signed  Proves a signed notification.
     * @param  LegacyConfirmation  $legacy  Proves a legacy notification by asking back.
     * @param  ClockInterface  $clock  The time of an answer that names none.
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function __construct(
        private PluginContext $context,
        private PayPalApi $api,
        private SignedNoticeProof $signed,
        private LegacyConfirmation $legacy,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Get an access token with the app's credentials, which proves them and changes nothing, and say which
     * environment it is and what of the settings is not yet right.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $proven = $this->api->checkCredentials($settings);
        if ($proven instanceof Refusal) {
            return new SelfTestOutcome(false, $proven->message);
        }
        $detail = "PayPal took the app's credentials, in its {$settings->environment} environment.";
        $signed = $settings->signedRefusal();
        $legacy = $settings->legacyRefusal();

        return new SelfTestOutcome(true, $detail.($signed === null ? '' : ' Signed notifications cannot be proven yet: '.$signed).($legacy === null ? '' : ' Legacy notifications cannot be confirmed yet: '.$legacy));
    }

    /**
     * Begin a checkout on PayPal's pages, or on its card fields where no way back is given: an order for a
     * checkout that charges, a setup token for one that only saves the payer's account or card. A checkout
     * begun before under the reference goes on with the last one while PayPal still has it and it is shown
     * the same way, and none is begun again while one on the list may hold the payment.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for, with its way back where the payer is sent away.
     * @return PaymentCheckoutStart|Refusal A refusal with code `malformed` for one begun before under the
     *                                      reference otherwise, one whose
     *                                      order begun before is approved, completed or holds a capture,
     *                                      and one begun too often; `unavailable` when PayPal was not
     *                                      asked, turned the call away, or did not show an order begun
     *                                      before.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal made the checkout.
     * @throws PluginNonsense When PayPal's answer does not send the payer to one of its own pages.
     */
    #[\Override]
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $type = $request->amount->amount === 0 ? 'setup' : 'order';
        if ($type === 'order' && PayPalValues::amount($request->amount) === null) {
            return self::malformed('PayPal takes this currency in whole units only, and the amount holds a part of one.');
        }
        $begun = $this->begun($request->reference);
        $requestId = $request->idempotencyKey;
        if ($begun !== []) {
            $last = $begun[array_key_last($begun)];
            if (! self::beganAs($last, $request->amount, $request->saveMethod)) {
                return self::malformed('A checkout was begun under this reference for another amount or saving.');
            }
            $open = $this->stillOpen($settings, $begun);
            if ($open instanceof Refusal) {
                return $open;
            }
            if ($open && self::wayBack($request) === $last['wayBack']) {
                return $this->started($last, $settings);
            }
            if (count($begun) >= self::MOST_BEGUN) {
                return self::malformed('A checkout was begun under this reference as often as the plugin begins one.');
            }
            // Run out, or begun again with another state or way back, whose return the old one cannot carry.
            $requestId .= ':again:'.$last['id'];
        }
        $answer = $type === 'order' ? $this->createOrder($settings, $request, $requestId) : $this->createSetup($settings, $request, $requestId);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $id = PayPalValues::id($answer->body['id'] ?? null);
        $address = $request->givesReturn() ? self::sendTo($answer->body) : '';
        if ($id === null || $address === null) {
            throw new PluginNonsense('PayPal\'s answer to a new checkout names no id, or no page of PayPal\'s to send the payer to.');
        }
        $kept = ['type' => $type, 'id' => $id, 'address' => $address, 'amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'saveMethod' => $request->saveMethod, 'wayBack' => self::wayBack($request)];
        $begun[] = $kept;
        $this->context->store->put(self::key($request->reference), ['begun' => $begun]);

        return $this->started($kept, $settings);
    }

    /**
     * Complete a checkout the payer came back from: capture the order begun last once, or keep the
     * account the payer approved. Every order begun under the reference is read first, and one that
     * already holds a capture answers its capture.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout as begun, and the query the payer came back with.
     * @return PaymentCheckoutOutcome|Refusal A refusal with code `malformed` for a checkout not begun here,
     *                                        begun otherwise, or a return from another checkout or naming
     *                                        none; `unavailable` when PayPal was not asked, turned the
     *                                        call away, or holds the order for the payer to approve still.
     *                                        A payment PayPal turned down is a failed charge.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal took the payment or kept the account.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $begun = $this->begun($completion->reference);
        if ($begun === []) {
            return self::malformed('No checkout was begun at PayPal under this reference.');
        }
        $kept = array_pop($begun);
        if (! self::beganAs($kept, $completion->amount, $completion->saveMethod)) {
            return self::malformed('The checkout was begun for another amount or saving.');
        }
        if ($completion->companyReference !== $kept['id'] || ! self::returnedFrom($kept, $completion->entry)) {
            return self::malformed('The payer came back from another checkout than the one begun last under this reference, or the return names none.');
        }

        return $kept['type'] === 'order' ? $this->completeOrder($settings, $kept['id'], self::orderIds($begun), $completion) : $this->completeSetup($settings, $kept['id'], $completion);
    }

    /**
     * Charge a saved account or card with the payer away. The orders made before under the reference are
     * read first, and one that holds a capture answers it, as does a failure kept under the reference. The
     * method is then read from the vault, and one it no longer holds fails for good. An order made under
     * the reference that holds nothing yet is captured; otherwise a new one is made, with no payment
     * source, so nothing can be taken by it alone, and its id is kept before it is captured with the
     * vault's id and a stored credential that says the merchant started the charge and the method was used
     * before. The capture carries the request's idempotency key, so a repeat moves money once.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     * @return PaymentCharge|Refusal A failed charge that never works for a method the vault does not hold,
     *                               or an amount with a part of a unit PayPal takes in whole units; a
     *                               refusal with code `malformed` for a charge sent before under the
     *                               reference for another amount; `unavailable` when PayPal was not
     *                               asked, turned the call away, or did not show what was read.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal took the payment.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $amount = PayPalValues::amount($request->amount);
        if ($amount === null) {
            return new PaymentCharge($request->reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $this->clock->now(), true, 'PART_OF_A_WHOLE_UNIT');
        }
        $charged = $this->charged($request->reference) ?? ['orders' => [], 'amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'failed' => null];
        if ($charged['amount'] !== $request->amount->amount || $charged['currency'] !== $request->amount->currency) {
            return self::malformed('A charge was sent under this reference for another amount.');
        }
        $open = null;
        foreach ($charged['orders'] as $orderId) {
            $order = $this->api->getOrder($settings, $orderId);
            if ($order instanceof Refusal) {
                return $order;
            }
            if ($order->notFound()) {
                continue;
            }
            if (! $order->succeeded()) {
                return $order->unavailable('reading an order made for a charge');
            }
            $capture = PayPalTranslation::captureOf($order->body);
            if ($capture !== null) {
                return PayPalTranslation::charge($capture, $request->reference, $request->amount, $this->clock->now());
            }
            $open = in_array($order->body['status'] ?? null, ['CREATED', 'APPROVED'], true) ? $orderId : null;
        }
        if ($charged['failed'] !== null) {
            return PayPalTranslation::refusedCharge($request->reference, $charged['failed'], $request->amount, $this->clock->now());
        }
        $method = $this->api->getPaymentToken($settings, $request->methodToken);
        if ($method instanceof Refusal) {
            return $method;
        }
        $type = $method->succeeded() ? PayPalTranslation::methodType($method->body) : null;
        if ($method->notFound() || ($method->succeeded() && $type === null)) {
            return $this->chargeFailed($request, $charged, 'INVALID_VAULT_ID');
        }
        if (! $method->succeeded() || $type === null) {
            return $method->unavailable('reading a saved method');
        }
        if ($open === null) {
            $made = $this->api->createOrder($settings, new OrderRequest(CheckoutPaymentIntent::CAPTURE, [self::purchaseUnit($request->reference, $request->description, $amount)]), $request->idempotencyKey.':order:'.count($charged['orders']));
            if ($made instanceof Refusal) {
                return $made;
            }
            if (! $made->succeeded()) {
                // An order made with no payment source takes nothing, so whatever came back nothing was taken.
                return $made->unavailable('making an order for a charge');
            }
            $open = PayPalValues::id($made->body['id'] ?? null) ?? throw new PluginNonsense('PayPal\'s answer to a new order names no id.');
            $charged['orders'][] = $open;
            $this->context->store->put(self::chargeKey($request->reference), $charged);
        }

        return $this->captureSaved($settings, $request, $open, $type, $charged);
    }

    /**
     * Give back all or part of a capture. A refund already made under the reference answers itself.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     * @return PaymentRefund|Refusal A refusal with code `notFound` for a capture PayPal does not have, or
     *                               that no order begun under the charge holds while every one was read;
     *                               `unavailable` when PayPal was not asked, turned the call away, or
     *                               no longer shows an order begun under the charge while none it shows
     *                               holds its capture, so that
     *                               whether the refund was made before cannot be read. A refund PayPal turned down is a failed refund, and one of
     *                               more than is left of its capture, or of a part of a unit of a currency
     *                               PayPal takes in whole units, never works; a refund asked again answers
     *                               as it now stands at PayPal.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal gave the money back.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $amount = PayPalValues::amount($request->amount);
        if ($amount === null) {
            return new PaymentRefund($request->reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $this->clock->now());
        }
        $orders = $this->ordersUnder($request->chargeReference);
        $shown = false;
        $unshown = false;
        foreach ($orders as $orderId) {
            $order = $this->api->getOrder($settings, $orderId);
            if ($order instanceof Refusal) {
                return $order;
            }
            if ($order->notFound()) {
                $unshown = true;

                continue;
            }
            if (! $order->succeeded()) {
                // A refund is asked for only once the orders show none under its reference (R162).
                return $order->unavailable('reading an order before a refund');
            }
            $made = PayPalTranslation::refundOf($order->body, $request->reference);
            if ($made !== null) {
                return PayPalTranslation::refund($made, $request->reference, $request->amount, $this->clock->now());
            }
            $shown = $shown || PayPalTranslation::holdsCapture($order->body, $request->chargeCompanyReference);
        }
        if ($orders !== [] && ! $shown && ! $unshown) {
            // Every order begun under the charge was read and none holds that capture: it is another charge's.
            return new Refusal(RefusalCode::NotFound, 'PayPal has no such payment to give back from.', 'No order begun under the charge holds that capture; nothing was asked of PayPal.');
        }
        if ($orders !== [] && ! $shown) {
            $this->log->error('No PayPal order under a charge shows its capture, so a refund of it was not asked for', ['reference' => $request->chargeReference]);

            return new Refusal(RefusalCode::Unavailable, 'PayPal no longer shows the order the payment was taken under, so whether it was given back before cannot be read.', 'The payment company did not show the order; nothing was asked of it.');
        }
        $refund = new RefundRequest;
        $refund->setAmount(new PayPalMoney($amount['currency_code'], $amount['value']));
        $refund->setCustomId(PayPalValues::customId($request->reference));
        $answer = $this->api->refundCapture($settings, $request->chargeCompanyReference, $refund, $request->idempotencyKey);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->succeeded()) {
            return PayPalTranslation::refund($answer->body, $request->reference, $request->amount, $this->clock->now());
        }
        if ($answer->notFound()) {
            return new Refusal(RefusalCode::NotFound, 'PayPal has no such payment to give back from.', 'The payment company does not have that charge.');
        }
        if ($answer->status === 422) {
            return PayPalTranslation::refusedRefund($request->reference, $answer->issue(), $request->amount, $this->clock->now());
        }

        return $answer->notDone('a refund');
    }

    /**
     * Delete a saved account from PayPal's vault. One already gone is removed already.
     *
     * @param  string  $token  The vault's id for it.
     * @return true|Refusal A refusal with code `unavailable` when PayPal was not asked, or turned the call away.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal deleted it.
     */
    #[\Override]
    public function removeMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $answer = $this->api->deletePaymentToken($settings, $token);
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return $answer->succeeded() || $answer->notFound() ? true : $answer->notDone('removing a saved account');
    }

    /**
     * Read a charge by the system's reference: the capture of an order begun under it, or made under it to
     * charge a saved method, every order on its lists read; a charge to a saved method that failed with
     * nothing captured is answered as it was kept.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @return PaymentCharge|Refusal|null Null when no order under the reference holds a capture; a refusal
     *                                    with code `unavailable` when PayPal cannot be asked now, or did
     *                                    not show an order and none shown holds a capture.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function readCharge(string $reference): PaymentCharge|Refusal|null
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $begun = $this->begun($reference);
        $charged = $this->charged($reference);
        $asked = $begun !== [] ? new Money($begun[0]['amount'], $begun[0]['currency']) : new Money($charged['amount'] ?? 0, $charged['currency'] ?? 'USD');
        $unread = null;
        foreach ($this->ordersUnder($reference) as $orderId) {
            $order = $this->api->getOrder($settings, $orderId);
            if ($order instanceof Refusal || (! $order->succeeded() && ! $order->notFound())) {
                $unread ??= $order instanceof Refusal ? $order : $order->unavailable('reading an order');

                continue;
            }
            $capture = $order->succeeded() ? PayPalTranslation::captureOf($order->body) : null;
            if ($capture !== null) {
                return PayPalTranslation::charge($capture, $reference, $asked, $this->clock->now());
            }
        }
        if ($unread === null && $charged !== null && $charged['failed'] !== null) {
            return PayPalTranslation::refusedCharge($reference, $charged['failed'], $asked, $this->clock->now());
        }

        // An order not read may hold the capture, so it is never answered as none.
        return $unread;
    }

    /**
     * Prove a call at the door: a signed notification by its signature, named by PayPal's id for it, and
     * one whose signature verified though its body does not read as a notification is proven about
     * itself, named by its transmission id, and processed to nothing; a legacy one is to be asked back,
     * named by the subscription it says it is about, and cannot be proven now while the settings that
     * confirm it are missing, so PayPal sends it again (R357), nor while it says it is of PayPal's other
     * environment than the one in the settings, which an error then says (R102).
     *
     * @param  IncomingCall  $call  The call as it arrived.
     *
     * @throws PluginTimedOut When a signing certificate cannot be fetched in time.
     * @throws PluginFailure When a certificate's answer is cut off past the size limit.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof|Refusal
    {
        if (SignedNoticeProof::isSigned($call)) {
            $proven = $this->signed->prove($call, $this->settings(), $this->context->cache);
            if ($proven !== true) {
                return $proven;
            }
            $notice = SignedNotice::read($call->body);
            if (is_string($notice)) {
                // PayPal signed it, so it is genuine: refused, it would be counted against PayPal's own address.
                $transmission = (string) $call->header('PAYPAL-TRANSMISSION-ID');

                return CallProof::proven($transmission, null, $transmission);
            }

            return CallProof::proven($notice->recordKey, null, $notice->eventId);
        }
        if (self::isLegacy($call)) {
            $notice = LegacyNotice::read($call->body);
            if (is_string($notice)) {
                return CallProof::refused($notice);
            }
            $settings = $this->settings();
            $missing = $settings->legacyRefusal();
            if ($missing !== null) {
                // Taken while it cannot be confirmed, a genuine message would be answered and never sent again.
                return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot confirm a legacy notification until its settings are complete.');
            }
            if ($notice->isSandbox() !== $settings->sandbox()) {
                if ($this->context->cache->claim('legacyEnvironmentError', self::ENVIRONMENT_ERROR_EVERY_SECONDS)) {
                    $this->log->error('A PayPal legacy notification is of PayPal\'s other environment than the one in the settings', ['environment' => $settings->environment]);
                }

                // The other environment answers INVALID to a genuine message, which would then be refused for good.
                return new Refusal(RefusalCode::Unavailable, 'The legacy notification is of PayPal\'s other environment than the one in the settings.', 'The plugin cannot confirm the call now.');
            }

            return CallProof::askBack($notice->recordKey);
        }

        return CallProof::refused('The call is neither a signed notification nor a legacy notification of PayPal\'s.');
    }

    /**
     * What is kept of a call ({@see KeptNotice}).
     *
     * @param  IncomingCall  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function keep(IncomingCall $call): string
    {
        return KeptNotice::of($call, self::isLegacy($call));
    }

    /**
     * The fields of a legacy notification that hold PayPal's own ids for a finished payment: the receipt
     * id of a payment by card without a PayPal account, which PayPal writes in groups of digits.
     *
     * @return list<string>
     */
    #[\Override]
    public function companyIdFields(): array
    {
        return ['receipt_id'];
    }

    /**
     * Prove a stored legacy notification by sending it back to PayPal.
     *
     * @param  IncomingCall  $call  The call as stored.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof|Refusal
    {
        if (! self::isLegacy($call)) {
            return CallProof::refused('Only a legacy notification is proven by asking PayPal back.');
        }

        return $this->legacy->prove($call, $this->settings());
    }

    /**
     * Process a proven call: answer what it reports, for the core to take. Processing changes nothing
     * here and asks nobody, so the same call processed again answers the same. A legacy notification
     * meant for another account than the one in the settings reports nothing.
     *
     * @param  IncomingCall  $call  The call as stored.
     * @return ProcessedCall|Refusal A refusal with code `unavailable` for a legacy notification while the
     *                               settings that say which account it must be meant for are missing.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall|Refusal
    {
        if (self::isLegacy($call)) {
            $notice = LegacyNotice::read($call->body);
            if (is_string($notice)) {
                return new ProcessedCall('The call is not a legacy notification of PayPal\'s, so nothing was done.');
            }
            $settings = $this->settings();
            $missing = $settings->legacyRefusal();
            if ($missing !== null) {
                return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot tell which account a legacy notification is meant for until its settings are complete.');
            }
            if (! $notice->meantFor($settings)) {
                return new ProcessedCall($notice->summary().' was meant for another account than the one in the settings, so it reports nothing.');
            }
            $report = $notice->report($call->receivedAt);

            return $report === null
                ? new ProcessedCall($notice->summary().' is about no subscription, so it reports nothing.')
                : new ProcessedCall($notice->summary().' reports '.$report->type->value.'.', [$report]);
        }
        $notice = SignedNotice::read($call->body);
        if (is_string($notice)) {
            return new ProcessedCall('The call is not one of PayPal\'s notifications, so nothing was done.');
        }

        return new ProcessedCall($notice->summary, $notice->report === null ? [] : [$notice->report]);
    }

    /**
     * Capture the order made to charge a saved method, with the vault's id as its payment source and a
     * stored credential that says the merchant started it with a method used before. A charge PayPal
     * turned down is kept as failed under the reference.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  PaymentChargeRequest  $request  The charge.
     * @param  string  $orderId  PayPal's id for the order.
     * @param  string  $type  The type of the method, `card` or `paypal`.
     * @param  array{orders: list<string>, amount: int, currency: string, failed: ?string}  $charged  What is kept of the charge.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal took the payment.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    private function captureSaved(PayPalSettings $settings, PaymentChargeRequest $request, string $orderId, string $type, array $charged): PaymentCharge|Refusal
    {
        $captured = $this->api->captureOrder($settings, $orderId, self::savedCapture($type, $request->methodToken), $request->idempotencyKey);
        if ($captured instanceof Refusal) {
            return $captured;
        }
        if ($captured->succeeded() || $captured->issue() === 'ORDER_ALREADY_CAPTURED') {
            $order = $captured->succeeded() ? $captured : $this->api->getOrder($settings, $orderId);
            $capture = $order instanceof PayPalAnswer && $order->succeeded() ? PayPalTranslation::captureOf($order->body) : null;
            if ($capture === null) {
                throw new PluginFailure('PayPal says the order of a charge was captured, and shows no capture of it.');
            }

            return PayPalTranslation::charge($capture, $request->reference, $request->amount, $this->clock->now());
        }
        if ($captured->status === 422) {
            return $this->chargeFailed($request, $charged, $captured->issue() ?? 'UNPROCESSABLE');
        }

        return $captured->notDone('capturing a charge to a saved method');
    }

    /**
     * A charge to a saved method that failed with nothing taken, kept so under its reference, so a repeat
     * and a read answer it alike.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     * @param  array{orders: list<string>, amount: int, currency: string, failed: ?string}  $charged  What is kept of the charge.
     * @param  string  $issue  The issue PayPal named, or that the plugin found.
     */
    private function chargeFailed(PaymentChargeRequest $request, array $charged, string $issue): PaymentCharge
    {
        $this->context->store->put(self::chargeKey($request->reference), [...$charged, 'failed' => $issue]);

        return PayPalTranslation::refusedCharge($request->reference, $issue, $request->amount, $this->clock->now());
    }

    /**
     * What is kept of a charge to a saved method under a reference: the orders made for it, in the order
     * made, the amount it was sent for and the issue it failed on; null when none was sent.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @return ?array{orders: list<string>, amount: int, currency: string, failed: ?string}
     */
    private function charged(string $reference): ?array
    {
        $kept = $this->context->store->get(self::chargeKey($reference));
        if (! is_array($kept) || ! is_array($kept['orders'] ?? null) || ! is_int($kept['amount'] ?? null) || ! is_string($kept['currency'] ?? null)) {
            return null;
        }
        $failed = $kept['failed'] ?? null;

        return [
            'orders' => array_values(array_filter($kept['orders'], static fn (mixed $id): bool => is_string($id))),
            'amount' => $kept['amount'],
            'currency' => $kept['currency'],
            'failed' => is_string($failed) ? $failed : null,
        ];
    }

    /**
     * PayPal's ids for every order under a reference: those begun for its checkouts, then those made to
     * charge a saved method.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @return list<string>
     */
    private function ordersUnder(string $reference): array
    {
        return [...self::orderIds($this->begun($reference)), ...($this->charged($reference)['orders'] ?? [])];
    }

    /**
     * How a checkout kept is shown: PayPal's page it sends the payer to, or its card fields.
     *
     * @param  array{type: string, id: string, address: string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
     * @param  PayPalSettings  $settings  The settings, which name the app's client id.
     *
     * @throws PluginNonsense When the presentation is not of its shape.
     */
    private function started(array $kept, PayPalSettings $settings): PaymentCheckoutStart
    {
        $presentation = $kept['wayBack'] === CardFields::WAY_BACK
            ? CardFields::presentation($kept['type'], $kept['id'], (string) $settings->clientId, $kept['currency'])
            : PaymentPresentation::redirect($kept['address']);

        return new PaymentCheckoutStart($presentation, $kept['id']);
    }

    /**
     * Capture an order, once: an order that already holds a capture answers it, and so does any other
     * order begun under the reference, which is read first.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  string  $orderId  PayPal's id for the order.
     * @param  list<string>  $others  PayPal's ids for the other orders begun under the reference.
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal took the payment.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    private function completeOrder(PayPalSettings $settings, string $orderId, array $others, PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        foreach ($others as $otherId) {
            $other = $this->api->getOrder($settings, $otherId);
            if ($other instanceof Refusal) {
                return $other;
            }
            if ($other->notFound()) {
                continue;
            }
            if (! $other->succeeded()) {
                return $other->unavailable('reading an order begun before');
            }
            if (PayPalTranslation::captureOf($other->body) !== null) {
                return $this->outcomeOf($other->body, $completion);
            }
        }
        $order = $this->api->getOrder($settings, $orderId);
        if ($order instanceof Refusal) {
            return $order;
        }
        if ($order->notFound()) {
            return $this->refusedCharge($completion, 'ORDER_EXPIRED');
        }
        if (! $order->succeeded()) {
            return $order->unavailable('reading an order');
        }
        if (PayPalTranslation::captureOf($order->body) !== null) {
            return $this->outcomeOf($order->body, $completion);
        }
        $status = $order->body['status'] ?? null;
        if (in_array($status, self::NOT_APPROVED, true)) {
            return self::notApproved();
        }
        if ($status === 'VOIDED') {
            return $this->refusedCharge($completion, 'ORDER_EXPIRED');
        }
        $captured = $this->api->captureOrder($settings, $orderId, new OrderCaptureRequest, $completion->idempotencyKey);
        if ($captured instanceof Refusal) {
            return $captured;
        }
        if ($captured->succeeded()) {
            return $this->outcomeOf($captured->body, $completion);
        }
        if ($captured->issue() === 'ORDER_ALREADY_CAPTURED') {
            // PayPal says it holds a capture, so a refusal here would say no money moved when some did.
            $again = $this->api->getOrder($settings, $orderId);
            if ($again instanceof Refusal || ! $again->succeeded() || PayPalTranslation::captureOf($again->body) === null) {
                throw new PluginFailure('PayPal says the order was captured, and the order could not be read.');
            }

            return $this->outcomeOf($again->body, $completion);
        }
        if ($captured->notFound()) {
            return $this->refusedCharge($completion, 'ORDER_EXPIRED');
        }
        if ($captured->status === 422 && $captured->issue() === 'ORDER_NOT_APPROVED') {
            return self::notApproved();
        }
        if ($captured->status === 422) {
            return $this->refusedCharge($completion, $captured->issue());
        }

        return $captured->notDone('capturing an order');
    }

    /**
     * Keep the account a payer approved for a setup token, once.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  string  $setupId  PayPal's id for the setup token.
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal kept the account.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    private function completeSetup(PayPalSettings $settings, string $setupId, PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $setup = $this->api->getSetupToken($settings, $setupId);
        if ($setup instanceof Refusal) {
            return $setup;
        }
        if ($setup->notFound()) {
            return new PaymentCheckoutOutcome(null, null, PaymentFailureReason::PayerMustAct);
        }
        if (! $setup->succeeded()) {
            return $setup->unavailable('reading a setup token');
        }
        if (! in_array($setup->body['status'] ?? null, ['APPROVED', 'VAULTED'], true)) {
            return new PaymentCheckoutOutcome(null, null, PaymentFailureReason::PayerMustAct);
        }
        $source = new PaymentTokenRequestPaymentSource;
        $source->setToken(new VaultTokenRequest($setupId, VaultTokenRequestType::SETUP_TOKEN));
        $made = $this->api->createPaymentToken($settings, new PaymentTokenRequest($source), $completion->idempotencyKey);
        if ($made instanceof Refusal) {
            return $made;
        }
        if ($made->status === 422) {
            return new PaymentCheckoutOutcome(null, null, PayPalTranslation::reasonOf($made->issue()));
        }
        if (! $made->succeeded()) {
            return $made->notDone('saving an account');
        }
        $token = $made->body['id'] ?? null;
        if (! is_string($token)) {
            throw new PluginNonsense('PayPal\'s answer to saving an account names no token.');
        }

        return new PaymentCheckoutOutcome(null, PayPalTranslation::savedMethod($token, $made->body));
    }

    /**
     * The outcome an order's capture gives, with the account it kept where one was to be saved.
     *
     * @param  array<array-key, mixed>  $order  The order, or the answer to its capture.
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     *
     * @throws PluginNonsense When the capture is not of its documented shape.
     */
    private function outcomeOf(array $order, PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome
    {
        $capture = PayPalTranslation::captureOf($order);
        if ($capture === null) {
            throw new PluginNonsense('PayPal\'s answer to a capture holds no capture.');
        }
        $charge = PayPalTranslation::charge($capture, $completion->reference, $completion->amount, $this->clock->now());

        return new PaymentCheckoutOutcome($charge, $completion->saveMethod ? PayPalTranslation::vaultedOf($order) : null);
    }

    /**
     * A checkout PayPal turned down before anything was taken.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     * @param  ?string  $issue  PayPal's issue.
     */
    private function refusedCharge(PaymentCheckoutCompletion $completion, ?string $issue): PaymentCheckoutOutcome
    {
        return new PaymentCheckoutOutcome(PayPalTranslation::refusedCharge($completion->reference, $issue, $completion->amount, $this->clock->now()));
    }

    /**
     * Create the order of a checkout that charges: one the payer approves on PayPal's pages, or one the
     * card fields attach a card to, which the vault keeps on success where the method is saved.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  string  $requestId  The idempotency key of the creation.
     * @return PayPalAnswer|Refusal The answer, which created it; a refusal with code `unavailable` when
     *                              PayPal was not asked, or turned the call away.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal made the order.
     */
    private function createOrder(PayPalSettings $settings, PaymentCheckoutRequest $request, string $requestId): PayPalAnswer|Refusal
    {
        $source = new PaymentSource;
        if ($request->givesReturn()) {
            $paypal = new PaypalWallet;
            $paypal->setExperienceContext(self::experience($request));
            if ($request->saveMethod) {
                $vault = new PaypalWalletVaultInstruction(PaypalPaymentTokenUsageType::MERCHANT);
                $vault->setStoreInVault(StoreInVaultInstruction::ON_SUCCESS);
                $vault->setCustomerType(PaypalPaymentTokenCustomerType::CONSUMER);
                $attributes = new PaypalWalletAttributes;
                $attributes->setVault($vault);
                $paypal->setAttributes($attributes);
            }
            $source->setPaypal($paypal);
        } else {
            // The card fields attach the card; the bank's check is asked for where the rules of the card's region ask it.
            $verification = new CardVerification;
            $verification->setMethod(OrdersCardVerificationMethod::SCA_WHEN_REQUIRED);
            $attributes = new CardAttributes;
            $attributes->setVerification($verification);
            if ($request->saveMethod) {
                $vault = new VaultInstructionBase;
                $vault->setStoreInVault(StoreInVaultInstruction::ON_SUCCESS);
                $attributes->setVault($vault);
            }
            $card = new CardRequest;
            $card->setAttributes($attributes);
            $source->setCard($card);
        }
        $amount = PayPalValues::amount($request->amount) ?? throw new \LogicException('The checkout\'s amount is held to what PayPal takes before it is begun.');
        $order = new OrderRequest(CheckoutPaymentIntent::CAPTURE, [self::purchaseUnit($request->reference, $request->description, $amount)]);
        $order->setPaymentSource($source);
        $answer = $this->api->createOrder($settings, $order, $requestId);

        return $answer instanceof Refusal || $answer->succeeded() ? $answer : $answer->notDone('creating an order');
    }

    /**
     * Create the setup token of a checkout that only saves the payer's account, or the card typed into the
     * card fields.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  string  $requestId  The idempotency key of the creation.
     * @return PayPalAnswer|Refusal The answer, which created it; a refusal with code `unavailable` when
     *                              PayPal was not asked, or turned the call away.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal made the setup token.
     */
    private function createSetup(PayPalSettings $settings, PaymentCheckoutRequest $request, string $requestId): PayPalAnswer|Refusal
    {
        $source = new SetupTokenRequestPaymentSource;
        if ($request->givesReturn()) {
            $paypal = new VaultPaypalWalletRequest;
            $paypal->setDescription(mb_substr($request->description, 0, self::DESCRIPTION_MAX_LENGTH));
            $paypal->setUsageType(UsageType::MERCHANT);
            $paypal->setCustomerType(PaypalPaymentTokenCustomerType::CONSUMER);
            $context = new VaultExperienceContext;
            $context->setReturnUrl(self::withState((string) $request->returnAddress, (string) $request->state));
            $context->setCancelUrl(self::withState((string) $request->cancelAddress, (string) $request->state));
            // A setup token takes the vault's own actions, and PayPal refuses an order's PAY_NOW as an invalid value.
            $context->setUserAction(VaultUserAction::SETUP_NOW);
            $context->setShippingPreference(ExperienceContextShippingPreference::NO_SHIPPING);
            $paypal->setExperienceContext($context);
            $source->setPaypal($paypal);
        } else {
            $card = new SetupTokenRequestCard;
            $card->setVerificationMethod(VaultCardVerificationMethod::SCA_WHEN_REQUIRED);
            $source->setCard($card);
        }
        $answer = $this->api->createSetupToken($settings, new SetupTokenRequest($source), $requestId);

        return $answer instanceof Refusal || $answer->succeeded() ? $answer : $answer->notDone('creating a setup token');
    }

    /**
     * Read every checkout begun before under a reference: whether PayPal still has the last, so the payer
     * can go on with it, or a refusal where one may hold the payment already.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  non-empty-list<array{type: string, id: string, address: string, amount: int, currency: string, saveMethod: bool, wayBack: string}>  $begun  The checkouts, in the order begun.
     * @return bool|Refusal Whether the last is still open; a refusal with code `malformed` where one is
     *                      approved, completed or holds a capture, and `unavailable` where one could not be read.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit.
     */
    private function stillOpen(PayPalSettings $settings, array $begun): bool|Refusal
    {
        $open = false;
        foreach ($begun as $kept) {
            $answer = $kept['type'] === 'order' ? $this->api->getOrder($settings, $kept['id']) : $this->api->getSetupToken($settings, $kept['id']);
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if ($answer->notFound()) {
                $open = false;

                continue;
            }
            if (! $answer->succeeded()) {
                return $answer->unavailable('reading a checkout');
            }
            $status = $answer->body['status'] ?? null;
            if (in_array($status, ['APPROVED', 'COMPLETED', 'VAULTED'], true) || PayPalTranslation::captureOf($answer->body) !== null) {
                return self::malformed('A checkout begun under this reference was approved or holds the payment, so no other is begun.');
            }
            $open = $status !== 'VOIDED';
        }

        return $open;
    }

    /**
     * How PayPal's pages are shown for an order, and where they send the payer back, with the checkout's
     * state added.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout, which gives its way back.
     */
    private static function experience(PaymentCheckoutRequest $request): PaypalWalletExperienceContext
    {
        $context = new PaypalWalletExperienceContext;
        $context->setReturnUrl(self::withState((string) $request->returnAddress, (string) $request->state));
        $context->setCancelUrl(self::withState((string) $request->cancelAddress, (string) $request->state));
        $context->setUserAction(PaypalExperienceUserAction::PAY_NOW);
        $context->setShippingPreference(PaypalWalletContextShippingPreference::NO_SHIPPING);

        return $context;
    }

    /**
     * The one purchase unit of an order: the system's reference as PayPal can keep it, the description
     * PayPal shows, and the amount.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  string  $description  What the payer reads.
     * @param  array{currency_code: string, value: string}  $amount  The amount, as PayPal writes it.
     */
    private static function purchaseUnit(string $reference, string $description, array $amount): PurchaseUnitRequest
    {
        $unit = new PurchaseUnitRequest(new AmountWithBreakdown($amount['currency_code'], $amount['value']));
        $unit->setCustomId(PayPalValues::customId($reference));
        $unit->setDescription(mb_substr($description, 0, self::DESCRIPTION_MAX_LENGTH));

        return $unit;
    }

    /**
     * The capture of an order made to charge a saved method: the vault's id as its payment source, and a
     * stored credential that says the merchant started it with a method used before; a card's also says the
     * charge is not one of a fixed series.
     *
     * @param  string  $type  The type of the method, `card` or `paypal`.
     * @param  string  $vaultId  The vault's id for the method.
     */
    private static function savedCapture(string $type, #[\SensitiveParameter] string $vaultId): OrderCaptureRequest
    {
        $source = new OrderCaptureRequestPaymentSource;
        if ($type === 'card') {
            $stored = new CardStoredCredential(PaymentInitiator::MERCHANT, StoredPaymentSourcePaymentType::UNSCHEDULED);
            $stored->setUsage(StoredPaymentSourceUsageType::SUBSEQUENT);
            $card = new CardRequest;
            $card->setVaultId($vaultId);
            $card->setStoredCredential($stored);
            $source->setCard($card);
        } else {
            $stored = new PaypalWalletStoredCredential(PaymentInitiator::MERCHANT);
            $stored->setUsage(StoredPaymentSourceUsageType::SUBSEQUENT);
            $paypal = new PaypalWallet;
            $paypal->setVaultId($vaultId);
            $paypal->setStoredCredential($stored);
            $source->setPaypal($paypal);
        }
        $capture = new OrderCaptureRequest;
        $capture->setPaymentSource($source);

        return $capture;
    }

    /**
     * An address with the checkout's state added to its query.
     *
     * @param  string  $address  The address, as the frontend registered it.
     * @param  string  $state  The state.
     */
    public static function withState(string $address, string $state): string
    {
        return $address.(str_contains($address, '?') ? '&' : '?').'state='.rawurlencode($state);
    }

    /**
     * The page of PayPal's a new checkout sends the payer to: its `payer-action` link, else its `approve`
     * link, when it is an HTTPS address on one of {@see PAYER_HOSTS}.
     *
     * @param  array<array-key, mixed>  $answer  PayPal's answer.
     */
    private static function sendTo(array $answer): ?string
    {
        $found = [];
        $links = $answer['links'] ?? null;
        foreach (is_array($links) ? $links : [] as $link) {
            if (is_array($link) && is_string($link['rel'] ?? null) && is_string($link['href'] ?? null)) {
                $found[$link['rel']] = $link['href'];
            }
        }
        $address = $found['payer-action'] ?? $found['approve'] ?? null;
        $host = $address === null ? null : parse_url($address, PHP_URL_HOST);

        return is_string($address) && str_starts_with($address, 'https://') && in_array($host, self::PAYER_HOSTS, true) ? $address : null;
    }

    /**
     * The checkouts begun under a reference, in the order they were begun; none when nothing is.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     * @return list<array{type: string, id: string, address: string, amount: int, currency: string, saveMethod: bool, wayBack: string}>
     */
    private function begun(string $reference): array
    {
        $stored = $this->context->store->get(self::key($reference));
        $begun = [];
        foreach (is_array($stored) && is_array($stored['begun'] ?? null) ? $stored['begun'] : [] as $kept) {
            // A checkout kept before the word kind became type names whether it is an order or a set-up `kind`.
            if (is_array($kept) && ! array_key_exists('type', $kept) && array_key_exists('kind', $kept)) {
                $kept['type'] = $kept['kind'];
            }
            if (! is_array($kept) || ! in_array($kept['type'] ?? null, ['order', 'setup'], true) || ! is_string($kept['id'] ?? null)
                || ! is_string($kept['address'] ?? null) || ! is_int($kept['amount'] ?? null) || ! is_string($kept['currency'] ?? null) || ! is_bool($kept['saveMethod'] ?? null)
                || ! is_string($kept['wayBack'] ?? null)) {
                continue;
            }
            $begun[] = ['type' => $kept['type'], 'id' => $kept['id'], 'address' => $kept['address'], 'amount' => $kept['amount'], 'currency' => $kept['currency'], 'saveMethod' => $kept['saveMethod'], 'wayBack' => $kept['wayBack']];
        }

        return $begun;
    }

    /**
     * PayPal's ids for the orders among checkouts begun.
     *
     * @param  list<array{type: string, id: string, address: string, amount: int, currency: string, saveMethod: bool, wayBack: string}>  $begun  The checkouts.
     * @return list<string>
     */
    private static function orderIds(array $begun): array
    {
        return array_values(array_map(static fn (array $kept): string => $kept['id'], array_filter($begun, static fn (array $kept): bool => $kept['type'] === 'order')));
    }

    /**
     * The ways back a checkout was begun with, its state in them, as one value to keep and compare; that
     * of the card fields for one given none.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout.
     */
    private static function wayBack(PaymentCheckoutRequest $request): string
    {
        if (! $request->givesReturn()) {
            return CardFields::WAY_BACK;
        }

        return hash('sha256', (string) json_encode([$request->returnAddress, $request->cancelAddress, $request->state]));
    }

    /**
     * Whether the query a payer came back with is the return of a checkout kept. An order's return names
     * the order as `token`, which it must. PayPal's guide to saving an account names no setup token on the
     * return, so a setup token's return is bound by the checkout's state alone, and one that names a setup
     * token as `approval_token_id` must name this one. The card fields' entry names the checkout's id
     * twice ({@see CardFields::enteredFor()}).
     *
     * @param  array{type: string, id: string, address: string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
     * @param  array<array-key, mixed>  $entry  The query.
     */
    private static function returnedFrom(array $kept, array $entry): bool
    {
        if ($kept['wayBack'] === CardFields::WAY_BACK) {
            return CardFields::enteredFor($kept['type'], $kept['id'], $entry);
        }
        if ($kept['type'] === 'order') {
            return ($entry['token'] ?? null) === $kept['id'];
        }

        return ! array_key_exists('approval_token_id', $entry) || $entry['approval_token_id'] === $kept['id'];
    }

    /**
     * Whether a checkout kept was begun for an amount and a saving.
     *
     * @param  array{type: string, id: string, address: string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
     * @param  Money  $amount  The amount.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    private static function beganAs(array $kept, Money $amount, bool $saveMethod): bool
    {
        return $kept['amount'] === $amount->amount && $kept['currency'] === $amount->currency && $kept['saveMethod'] === $saveMethod;
    }

    /**
     * The store's key for a checkout.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     */
    private static function key(string $reference): string
    {
        // A store's key has at most 200 characters, and a reference may have as many.
        return strlen($reference) <= 180 ? 'checkout:'.$reference : 'checkout#'.hash('sha256', $reference);
    }

    /**
     * The store's key for a charge to a saved method.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    private static function chargeKey(string $reference): string
    {
        return strlen($reference) <= 180 ? 'charge:'.$reference : 'charge#'.hash('sha256', $reference);
    }

    /**
     * Whether a call is a legacy notification: form-encoded, and not a signed notification, which a call
     * carrying PayPal's signature always is, whatever its type ({@see SignedNoticeProof::isSigned()}). The
     * manifest keeps the signature's header, so a call as stored is told apart the same way, and proving,
     * keeping and processing it never take it for the other type.
     *
     * @param  IncomingCall  $call  The call, as it arrived or as stored.
     */
    private static function isLegacy(IncomingCall $call): bool
    {
        return ! SignedNoticeProof::isSigned($call) && str_starts_with(strtolower(trim((string) $call->contentType)), 'application/x-www-form-urlencoded');
    }

    /**
     * The settings as saved.
     */
    private function settings(): PayPalSettings
    {
        return PayPalSettings::read($this->context->settings);
    }

    /**
     * The refusal of a completion made before the payer approved the order: nothing was declined, the
     * order stays open, and the same completion captures once the payer approves.
     */
    private static function notApproved(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'The payer has not approved the payment on PayPal\'s pages yet.', 'The order waits for the payer; nothing was taken or declined.');
    }

    /**
     * The refusal of a call that cannot be made as asked.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function malformed(string $why): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'PayPal cannot be asked that.', $why);
    }
}
