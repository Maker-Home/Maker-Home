<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\ProviderIdFields;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SettlementReports;
use App\Contracts\Capabilities\SubscriptionPaymentReports;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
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
use PaypalServerSdkLib\Models\VaultCardExperienceContext;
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
 * A checkout shows PayPal's button and its card fields on the checkout page ({@see CheckoutFields}). The
 * instruction to save a method belongs to the payment source, so a checkout that charges is two Orders v2
 * orders, `intent` CAPTURE, each with one purchase unit keeping the system's reference in `custom_id`: one
 * with PayPal as its payment source, which the button approves, and one with a card, which the card fields
 * attach the card the payer types to. One that only saves is two Vault v3 setup tokens likewise. The
 * button's order or setup token is given the checkout's return and cancel addresses with the checkout's
 * `state` added to their query, since PayPal's script may send the whole page away: the payer then comes
 * back to the frontend's two fixed pages with the value that names the checkout (R247), and PayPal adds
 * its own id for an order to it as `token` (its guide to saving an account names none for a setup token).
 * PayPal makes a setup token or an order that saves for the button only with those addresses, so a
 * checkout given none that saves draws the card fields alone. Both ids are kept under the checkout's
 * reference before anything is captured, the button's being the checkout's id where there is one; the one
 * the payer does not use is left to run out at PayPal. Every checkout begun under a reference stays on
 * that reference's list in the plugin's store, in the order they were begun, each with the amount and the
 * saving the checkout was begun with and a digest of its state and its ways back; a new one is added and
 * never put in an older one's place. The list is written while
 * the checkout begins, inside the operation's transaction; nothing else is ever written there, since the
 * other calls are made outside any transaction. A completion is held to the one begun last: it completes
 * only that, for what it was begun with, named by the id the beginning answered both in the completion
 * and in the script's entry or the payer's query, so an entry or a query a payer brings back from another
 * checkout completes nothing. A checkout begun again under the same reference, with the same state and the
 * same ways back, goes on with the last orders while PayPal still has them, so a payer who turned back and
 * tries again pays one order. It is given new ones once PayPal has let one of the last run out, or when it is begun again with
 * another state or way back, since the last order's return carries its own state, which no longer names
 * the checkout (R247). Before anything is begun again every order on the list is read, and a new
 * beginning is refused while one of them is approved, completed or holds a capture, so a payment the
 * payer already gave is never taken a second time (R162). Completing the order the payer approved first
 * reads every other order on the list, its twin among them, and where one holds a capture, captured by a completion that was on its way
 * when the new one was begun, it captures nothing and answers that capture. A read of the charge and a
 * refund look at every order on the list.
 *
 * Completing reads the order first, and captures it only when it holds no capture (P2-12's rule); the
 * capture carries the completion's idempotency key as `PayPal-Request-Id`, and so do the order's creation,
 * a refund and the saving of an account, so a repeat answers what the first did and moves money once
 * (PAY-16). A charge whose answer was lost is read again by the reference ({@see getCharge()}). A refund
 * likewise looks for itself among the orders' refunds before it is asked for, and is asked for nothing
 * while no order under the charge can be shown: PayPal is then asked nothing, and an error says so, since
 * it lasts until an admin acts. A payment PayPal turned down
 * is a failed charge with its reason ({@see PayPalTranslation}), and a refund of more than is left of its
 * capture a failed refund that never works. PayPal failing, over its limit or out of reach is never a
 * failed charge. A call is refused as unavailable only when nothing was sent, or PayPal turned it away
 * with a status it documents for a call it did nothing with; an answer of a call that acts which may have
 * come after PayPal acted (PayPal failing on its side, a 409 for a request still in progress, a status or
 * a body not documented, no answer in time) throws, so the core holds its outcome as unknown and settles
 * it by reading it ({@see PayPalResponse::notDone()}). A completion made before the payer approved is
 * refused as unavailable and leaves the order open. A refund looks for itself on the order first and is
 * asked for only once the order was read. An amount the system counts in minor units is sent in the units
 * PayPal takes, and the system's reference as PayPal can keep it ({@see PayPalValues}).
 *
 * A saved account or card is charged with the payer away by an order made with no payment source, its
 * id kept in the plugin's store under the charge's reference before anything is captured, and then
 * captured with the vault's id as its payment source and a stored credential that says the merchant
 * started it ({@see chargePaymentMethod()}): so a charge whose answer was lost is read again by its
 * reference, and a repeat reads that order first and captures it once. A method the vault no longer
 * holds, and a charge PayPal turned down, fail and are kept so under the reference. A signed notification is proven at the door
 * ({@see SignedNoticeProof}) and named by PayPal's own id for it; a legacy one is stored unproven and
 * proven by asking PayPal back ({@see LegacyConfirmation}). What each reports is answered in what
 * processing it gives ({@see WebhookResult}), and the core takes it from there and decides what it means.
 * The account's withdrawals are read as its payouts, each with what it carried ({@see PayPalReading}), and
 * the payments of the subscriptions PayPal runs itself are read by each subscription's id
 * ({@see PayPalSubscriptionPayments}).
 * No card number, expiry or security code is ever asked for or passed on: the payer types those only in
 * PayPal's own frames and window. No body of a call, no credential, no token and nothing of the payer is ever logged.
 */
final readonly class PayPalPayments implements PaymentInterface, PluginStatus, ProviderIdFields, SettlementReports, SubscriptionPaymentReports, WebhookReceiver
{
    /** The most orders begun under one reference, past which none is begun again. */
    public const int MOST_BEGUN = 20;

    /** The fewest seconds between two errors about a legacy notification of PayPal's other environment. */
    public const int ENVIRONMENT_ERROR_EVERY_SECONDS = 3_600;

    /** The start of the key in the plugin's store under which a reading PayPal refused until an admin acts is kept. */
    private const string PROBLEM_KEY = 'problem:';

    /** The reading of the withdrawals, as payouts. */
    private const string PAYOUTS = 'payouts';

    /** The reading of the subscriptions' payments. */
    private const string SUBSCRIPTION_PAYMENTS = 'subscriptionPayments';

    /** The start of the key in the plugin's store under which a transmission's event is kept. */
    private const string TRANSMISSION_KEY = 'transmission:';

    /** The longest description PayPal shows for a purchase. */
    private const int DESCRIPTION_MAX_LENGTH = 127;

    /** The order statuses in which the payer has not yet approved the payment. */
    private const array NOT_APPROVED = ['CREATED', 'PAYER_ACTION_REQUIRED', 'SAVED'];

    /**
     * @param  PluginContext  $context  Its settings, its store and its memory.
     * @param  PayPalApi  $api  PayPal's REST API.
     * @param  SignedNoticeProof  $signed  Proves a signed notification.
     * @param  LegacyConfirmation  $legacy  Proves a legacy notification by asking back.
     * @param  PayPalReading  $reading  Reads the withdrawals, as payouts.
     * @param  PayPalSubscriptionPayments  $subscriptionPayments  Reads the payments of the subscriptions PayPal runs itself.
     * @param  ClockInterface  $clock  The time of an answer that names none.
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function __construct(
        private PluginContext $context,
        private PayPalApi $api,
        private SignedNoticeProof $signed,
        private LegacyConfirmation $legacy,
        private PayPalReading $reading,
        private PayPalSubscriptionPayments $subscriptionPayments,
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
     * Begin a checkout on PayPal's button and card fields: two orders for a checkout that charges, two
     * setup tokens for one that only saves the payer's account or card, one for each payment source the
     * page draws, both kept before the page is drawn. A checkout begun before under the reference goes on
     * with the last while PayPal still has both and its ways back are the same, and none is begun again
     * while one on the list may hold the payment.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for, with its way back where the client gives one.
     * @return PaymentCheckout|Refusal A refusal with code `invalidArgument` for one begun before under the
     *                                 reference otherwise, one whose
     *                                 order begun before is approved, completed or holds a capture,
     *                                 and one begun too often; `unavailable` when PayPal was not
     *                                 asked, turned the call away, or did not show an order begun
     *                                 before.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal made the checkout.
     * @throws PluginNonsense When PayPal's answer names no id.
     */
    #[\Override]
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $type = $request->amount->amount === 0 ? 'setup' : 'order';
        if ($type === 'order' && PayPalValues::amount($request->amount) === null) {
            return self::invalidArgument('PayPal takes this currency in whole units only, and the amount holds a part of one.');
        }
        $begun = $this->begun($request->referenceId);
        $requestId = $request->idempotencyKey;
        if ($begun !== []) {
            $last = $begun[array_key_last($begun)];
            if (! self::beganAs($last, $request->amount, $request->saveMethod)) {
                return self::invalidArgument('A checkout was begun under this reference for another amount or saving.');
            }
            $open = $this->stillOpen($settings, $begun);
            if ($open instanceof Refusal) {
                return $open;
            }
            if ($open && self::wayBack($request) === $last['wayBack']) {
                return $this->started($last, $settings);
            }
            if (count($begun) >= self::MOST_BEGUN) {
                return self::invalidArgument('A checkout was begun under this reference as often as the plugin begins one.');
            }
            // Run out, or begun again with another state or way back, whose return the old one cannot carry.
            $requestId .= ':again:'.$last['id'];
        }
        $paypal = null;
        if ($request->givesReturn() || ($type === 'order' && ! $request->saveMethod)) {
            $paypal = $this->made($type === 'order' ? $this->createOrder($settings, $request, $requestId, 'paypal') : $this->createSetup($settings, $request, $requestId, 'paypal'));
            if ($paypal instanceof Refusal) {
                return $paypal;
            }
        }
        $card = $this->made($type === 'order' ? $this->createOrder($settings, $request, $requestId.':card', 'card') : $this->createSetup($settings, $request, $requestId.':card', 'card'));
        if ($card instanceof Refusal) {
            return $card;
        }
        $kept = ['type' => $type, 'id' => $paypal ?? $card, 'paypal' => $paypal, 'card' => $card, 'amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'saveMethod' => $request->saveMethod, 'wayBack' => self::wayBack($request)];
        $begun[] = $kept;
        $this->context->store->put(self::key($request->referenceId), ['begun' => $begun]);

        return $this->started($kept, $settings);
    }

    /**
     * Complete a checkout: capture once the order of the checkout begun last that PayPal approved, or keep
     * the account or the card of the setup token PayPal approved. What PayPal approved is named by what the
     * plugin's script handed back, or by the query a payer comes back with when PayPal's script sent the
     * whole page away. Every other order begun under the reference, the approved one's twin first, is read
     * first, and one that already holds a capture answers its capture.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout as begun, and the script's entry or the query the payer came back with.
     * @return PaymentCheckoutResult|Refusal A refusal with code `invalidArgument` for a checkout not begun here,
     *                                       begun otherwise, or an entry or a return of another checkout or
     *                                       naming none; `unavailable` when PayPal was not asked, turned the
     *                                       call away, or holds the order for the payer to approve still.
     *                                       A payment PayPal turned down is a failed charge.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal took the payment or kept the account.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $begun = $this->begun($completion->referenceId);
        if ($begun === []) {
            return self::invalidArgument('No checkout was begun at PayPal under this reference.');
        }
        $kept = array_pop($begun);
        if (! self::beganAs($kept, $completion->amount, $completion->saveMethod)) {
            return self::invalidArgument('The checkout was begun for another amount or saving.');
        }
        $approved = $completion->providerReference === $kept['id'] ? self::approvedIn($kept, $completion->entry) : null;
        if ($approved === null) {
            return self::invalidArgument('The entry or the return is of another checkout than the one begun last under this reference, or names none.');
        }
        $twins = array_values(array_diff(self::idsOf($kept), [$approved]));

        return $kept['type'] === 'order'
            ? $this->completeOrder($settings, $approved, [...$twins, ...self::orderIds($begun)], $completion)
            : $this->completeSetup($settings, $approved, $twins, $completion);
    }

    /**
     * Charge a saved account or card with the payer away. The orders made before under the reference are
     * read first, and one that holds a capture answers it, as does a failure kept under the reference. The
     * method is then read from the vault, and one it no longer holds fails for good. An order made under
     * the reference that holds nothing yet is captured; otherwise a new one is made, with no payment
     * source, so nothing can be taken by it alone, and its id is kept before it is captured with the
     * vault's id and a stored credential that says the merchant started the charge and the method was used
     * before, and, for a card, whether the charge is recurring. The capture carries the request's idempotency
     * key, so a repeat moves money once.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     * @return PaymentCharge|Refusal A failed charge that never works for a method the vault does not hold,
     *                               or an amount with a part of a unit PayPal takes in whole units; a
     *                               refusal with code `invalidArgument` for a charge sent before under the
     *                               reference for another amount; `unavailable` when PayPal was not
     *                               asked, turned the call away, or did not show what was read.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal took the payment.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $amount = PayPalValues::amount($request->amount);
        if ($amount === null) {
            return new PaymentCharge($request->referenceId, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $this->clock->now(), true, 'PART_OF_A_WHOLE_UNIT');
        }
        $charged = $this->charged($request->referenceId) ?? ['orders' => [], 'amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'failed' => null];
        if ($charged['amount'] !== $request->amount->amount || $charged['currency'] !== $request->amount->currency) {
            return self::invalidArgument('A charge was sent under this reference for another amount.');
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
                return PayPalTranslation::charge($capture, $request->referenceId, $request->amount, $this->clock->now());
            }
            $open = in_array($order->body['status'] ?? null, ['CREATED', 'APPROVED'], true) ? $orderId : null;
        }
        if ($charged['failed'] !== null) {
            return PayPalTranslation::refusedCharge($request->referenceId, $charged['failed'], $request->amount, $this->clock->now());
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
            $made = $this->api->createOrder($settings, new OrderRequest(CheckoutPaymentIntent::CAPTURE, [self::purchaseUnit($request->referenceId, $request->description, $amount)]), $request->idempotencyKey.':order:'.count($charged['orders']));
            if ($made instanceof Refusal) {
                return $made;
            }
            if (! $made->succeeded()) {
                // An order made with no payment source takes nothing, so whatever came back nothing was taken.
                return $made->unavailable('making an order for a charge');
            }
            $open = PayPalValues::id($made->body['id'] ?? null) ?? throw new PluginNonsense('PayPal\'s answer to a new order names no id.');
            $charged['orders'][] = $open;
            $this->context->store->put(self::chargeKey($request->referenceId), $charged);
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
            return new PaymentRefund($request->referenceId, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $this->clock->now());
        }
        $orders = $this->ordersUnder($request->chargeReferenceId);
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
            $made = PayPalTranslation::refundOf($order->body, $request->referenceId);
            if ($made !== null) {
                return PayPalTranslation::refund($made, $request->referenceId, $request->amount, $this->clock->now());
            }
            $shown = $shown || PayPalTranslation::holdsCapture($order->body, $request->chargeProviderReference);
        }
        if ($orders !== [] && ! $shown && ! $unshown) {
            // Every order begun under the charge was read and none holds that capture: it is another charge's.
            return new Refusal(RefusalCode::NotFound, 'PayPal has no such payment to give back from.', 'No order begun under the charge holds that capture; nothing was asked of PayPal.');
        }
        if ($orders !== [] && ! $shown) {
            $this->log->error('No PayPal order under a charge shows its capture, so a refund of it was not asked for', ['reference' => $request->chargeReferenceId]);

            return new Refusal(RefusalCode::Unavailable, 'PayPal no longer shows the order the payment was taken under, so whether it was given back before cannot be read.', 'The payment company did not show the order; nothing was asked of it.');
        }
        $refund = new RefundRequest;
        $refund->setAmount(new PayPalMoney($amount['currency_code'], $amount['value']));
        $refund->setCustomId(PayPalValues::customId($request->referenceId));
        $response = $this->api->refundCapture($settings, $request->chargeProviderReference, $refund, $request->idempotencyKey);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response->succeeded()) {
            return PayPalTranslation::refund($response->body, $request->referenceId, $request->amount, $this->clock->now());
        }
        if ($response->notFound()) {
            return new Refusal(RefusalCode::NotFound, 'PayPal has no such payment to give back from.', 'The payment company does not have that charge.');
        }
        if ($response->status === 422) {
            return PayPalTranslation::refusedRefund($request->referenceId, $response->issue(), $request->amount, $this->clock->now());
        }

        return $response->notDone('a refund');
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
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $response = $this->api->deletePaymentToken($settings, $token);
        if ($response instanceof Refusal) {
            return $response;
        }

        return $response->succeeded() || $response->notFound() ? true : $response->notDone('removing a saved account');
    }

    /**
     * Read a charge by the system's reference: the capture of an order begun under it, or made under it to
     * charge a saved method, every order on its lists read; a charge to a saved method that failed with
     * nothing captured is answered as it was kept.
     *
     * @param  string  $referenceId  The system's own id for the charge.
     * @return PaymentCharge|Refusal|null Null when no order under the reference holds a capture; a refusal
     *                                    with code `unavailable` when PayPal cannot be asked now, or did
     *                                    not show an order and none shown holds a capture.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    #[\Override]
    public function getCharge(string $referenceId): PaymentCharge|Refusal|null
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $begun = $this->begun($referenceId);
        $charged = $this->charged($referenceId);
        $asked = $begun !== [] ? new Money($begun[0]['amount'], $begun[0]['currency']) : new Money($charged['amount'] ?? 0, $charged['currency'] ?? 'USD');
        $unread = null;
        foreach ($this->ordersUnder($referenceId) as $orderId) {
            $order = $this->api->getOrder($settings, $orderId);
            if ($order instanceof Refusal || (! $order->succeeded() && ! $order->notFound())) {
                $unread ??= $order instanceof Refusal ? $order : $order->unavailable('reading an order');

                continue;
            }
            $capture = $order->succeeded() ? PayPalTranslation::captureOf($order->body) : null;
            if ($capture !== null) {
                return PayPalTranslation::charge($capture, $referenceId, $asked, $this->clock->now());
            }
        }
        if ($unread === null && $charged !== null && $charged['failed'] !== null) {
            return PayPalTranslation::refusedCharge($referenceId, $charged['failed'], $asked, $this->clock->now());
        }

        // An order not read may hold the capture, so it is never answered as none.
        return $unread;
    }

    /**
     * Verify a call at the door: a signed notification by its signature, named by PayPal's id for it, or
     * by the event its transmission carried before ({@see deliveryOf()}), and one whose signature verified though its body does not read as a notification is verified about
     * itself, named by its transmission id, and handled to nothing; a legacy one is to be asked back,
     * named by the subscription it says it is about, and cannot be verified now while the settings that
     * confirm it are missing, so PayPal sends it again (R357), nor while it says it is of PayPal's other
     * environment than the one in the settings, which an error then says (R102).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     *
     * @throws PluginTimedOut When a signing certificate cannot be fetched in time.
     * @throws PluginFailure When a certificate's answer is cut off past the size limit.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        if (SignedNoticeProof::isSigned($call)) {
            $proven = $this->signed->prove($call, $this->settings(), $this->context->cache);
            if ($proven !== true) {
                return $proven;
            }
            $transmission = (string) $call->header('PAYPAL-TRANSMISSION-ID');
            $notice = SignedNotice::read($call->body);
            if (is_string($notice)) {
                // PayPal signed it, so it is genuine: refused, it would be counted against PayPal's own address.
                return WebhookVerification::verified($transmission, null, $this->deliveryOf($transmission, $transmission, $call->receivedAt));
            }

            return WebhookVerification::verified($notice->recordKey, null, $this->deliveryOf($notice->eventId, $transmission, $call->receivedAt));
        }
        if (self::isLegacy($call)) {
            $notice = LegacyNotice::read($call->body);
            if (is_string($notice)) {
                return WebhookVerification::refused($notice);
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

            return WebhookVerification::verifyWithSender($notice->recordKey);
        }

        return WebhookVerification::refused('The call is neither a signed notification nor a legacy notification of PayPal\'s.');
    }

    /**
     * What is kept of a call ({@see KeptNotice}).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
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
    public function providerIdFields(): array
    {
        return ['receipt_id'];
    }

    /**
     * Verify a stored legacy notification by sending it back to PayPal.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        if (! self::isLegacy($call)) {
            return WebhookVerification::refused('Only a legacy notification is proven by asking PayPal back.');
        }

        return $this->legacy->prove($call, $this->settings());
    }

    /**
     * Handle a verified call: answer what it reports, for the core to take. Handling changes nothing
     * here. A legacy notification meant for another account than the one in the settings reports
     * nothing. A signed notification reports what PayPal answers when the thing it names is read back
     * ({@see SignedNoticeReadBack}), never what its body says.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookResult|Refusal A refusal with code `unavailable` for a legacy notification while the
     *                               settings that say which account it must be meant for are missing.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time to read a signed notification's thing back.
     * @throws PluginFailure When that read cannot be made, so the fault is recorded for an admin to see.
     * @throws PluginNonsense When PayPal's answer to that read is of another thing than was asked for.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        if (self::isLegacy($call)) {
            $notice = LegacyNotice::read($call->body);
            if (is_string($notice)) {
                return new WebhookResult('The call is not a legacy notification of PayPal\'s, so nothing was done.');
            }
            $settings = $this->settings();
            $missing = $settings->legacyRefusal();
            if ($missing !== null) {
                return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot tell which account a legacy notification is meant for until its settings are complete.');
            }
            if (! $notice->meantFor($settings)) {
                return new WebhookResult($notice->summary().' was meant for another account than the one in the settings, so it reports nothing.');
            }
            $report = $notice->report($call->receivedAt);

            return $report === null
                ? new WebhookResult($notice->summary().' is about no subscription, so it reports nothing.')
                : new WebhookResult($notice->summary().' reports '.$report->type->value.'.', [$report]);
        }
        $notice = SignedNotice::read($call->body);
        if (is_string($notice)) {
            return new WebhookResult('The call is not one of PayPal\'s notifications, so nothing was done.');
        }

        return (new SignedNoticeReadBack($this->api, $this->log))->process($notice, $this->settings(), $call->receivedAt);
    }

    /**
     * The id a signed notification is taken once by: its event's id, unless its transmission arrived
     * before with another event, when it is that event's id, so the door answers it as taken (INT-9,
     * R205, R649). PayPal sends one event in one transmission; its signature covers the transmission's id
     * and only a checksum of the body, so another event under a transmission seen before is a body
     * rewritten to the same checksum, and an error says so, once for the transmission however often it
     * comes. Each transmission's event is kept in the plugin's store with when it arrived, written inside
     * the door's transaction, so it is kept exactly when the call is. An entry is needed for the three days
     * a transmission's signature is taken ({@see SignedNoticeProof::WINDOW_SECONDS}), and nothing removes
     * it after: a plugin has no scheduled work of its own and its store lists no keys, so only the core
     * could purge it, by the time it keeps.
     *
     * @param  string  $eventId  The notification's event's id, or its transmission's id where its body
     *                           does not read as a notification.
     * @param  string  $transmission  Its transmission's id, which the signature covers.
     * @param  \DateTimeImmutable  $arrivedAt  When the call arrived.
     */
    private function deliveryOf(string $eventId, string $transmission, \DateTimeImmutable $arrivedAt): string
    {
        $key = self::TRANSMISSION_KEY.$transmission;
        $before = $this->context->store->get($key);
        $first = is_array($before) && is_string($before['event'] ?? null) && $before['event'] !== '' ? $before['event'] : null;
        if ($first === null) {
            $this->context->store->put($key, ['event' => $eventId, 'at' => $arrivedAt->getTimestamp(), 'logged' => false]);

            return $eventId;
        }
        if ($first !== $eventId && ($before['logged'] ?? null) !== true) {
            $this->log->error('A signed PayPal notification carries another event than its transmission carried before, so its body was changed and it is taken as that one');
            $this->context->store->put($key, [...$before, 'logged' => true]);
        }

        return $first;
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
        $captured = $this->api->captureOrder($settings, $orderId, self::savedCapture($type, $request->methodToken, $request->recurring), $request->idempotencyKey);
        if ($captured instanceof Refusal) {
            return $captured;
        }
        if ($captured->succeeded() || $captured->issue() === 'ORDER_ALREADY_CAPTURED') {
            $order = $captured->succeeded() ? $captured : $this->api->getOrder($settings, $orderId);
            $capture = $order instanceof PayPalResponse && $order->succeeded() ? PayPalTranslation::captureOf($order->body) : null;
            if ($capture === null) {
                throw new PluginFailure('PayPal says the order of a charge was captured, and shows no capture of it.');
            }

            return PayPalTranslation::charge($capture, $request->referenceId, $request->amount, $this->clock->now());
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
        $this->context->store->put(self::chargeKey($request->referenceId), [...$charged, 'failed' => $issue]);

        return PayPalTranslation::refusedCharge($request->referenceId, $issue, $request->amount, $this->clock->now());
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
     * How a checkout kept is shown: PayPal's button and its card fields.
     *
     * @param  array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
     * @param  PayPalSettings  $settings  The settings, which name the app's client id.
     *
     * @throws PluginNonsense When the presentation is not of its shape.
     */
    private function started(array $kept, PayPalSettings $settings): PaymentCheckout
    {
        $presentation = CheckoutFields::presentation($kept['type'], $kept['id'], $kept['paypal'], $kept['card'], (string) $settings->clientId, $kept['currency']);

        return new PaymentCheckout($presentation, $kept['id']);
    }

    /**
     * Capture an order, once: an order that already holds a capture answers it, and so does any other
     * order begun under the reference, its twin of the same checkout first, which is read first.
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
    private function completeOrder(PayPalSettings $settings, string $orderId, array $others, PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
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
     * Keep the account or the card a payer approved for a setup token, once: its twin of the same checkout
     * is read first, and where the twin was kept in the vault already, by a completion before, the method
     * made of the twin is answered, since PayPal answers a setup token made into a method again with the
     * same method, so one checkout saves one method.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  string  $setupId  PayPal's id for the setup token approved.
     * @param  list<string>  $twins  PayPal's ids for the other setup token of the checkout.
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal kept the account.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape.
     */
    private function completeSetup(PayPalSettings $settings, string $setupId, array $twins, PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        foreach ($twins as $twinId) {
            $twin = $this->api->getSetupToken($settings, $twinId);
            if ($twin instanceof Refusal) {
                return $twin;
            }
            if ($twin->notFound()) {
                continue;
            }
            if (! $twin->succeeded()) {
                return $twin->unavailable('reading a setup token begun beside it');
            }
            if (in_array($twin->body['status'] ?? null, ['VAULTED', 'TOKENIZED'], true)) {
                $setupId = $twinId;

                break;
            }
        }
        $setup = $this->api->getSetupToken($settings, $setupId);
        if ($setup instanceof Refusal) {
            return $setup;
        }
        if ($setup->notFound()) {
            return new PaymentCheckoutResult(null, null, PaymentFailureReason::PayerMustAct);
        }
        if (! $setup->succeeded()) {
            return $setup->unavailable('reading a setup token');
        }
        if (! in_array($setup->body['status'] ?? null, ['APPROVED', 'VAULTED'], true)) {
            return new PaymentCheckoutResult(null, null, PaymentFailureReason::PayerMustAct);
        }
        $source = new PaymentTokenRequestPaymentSource;
        $source->setToken(new VaultTokenRequest($setupId, VaultTokenRequestType::SETUP_TOKEN));
        $made = $this->api->createPaymentToken($settings, new PaymentTokenRequest($source), $completion->idempotencyKey);
        if ($made instanceof Refusal) {
            return $made;
        }
        if ($made->status === 422) {
            return new PaymentCheckoutResult(null, null, PayPalTranslation::reasonOf($made->issue()));
        }
        if (! $made->succeeded()) {
            return $made->notDone('saving an account');
        }
        $token = $made->body['id'] ?? null;
        if (! is_string($token)) {
            throw new PluginNonsense('PayPal\'s answer to saving an account names no token.');
        }

        return new PaymentCheckoutResult(null, PayPalTranslation::savedMethod($token, $made->body));
    }

    /**
     * The outcome an order's capture gives, with the account it kept where one was to be saved.
     *
     * @param  array<array-key, mixed>  $order  The order, or the answer to its capture.
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     *
     * @throws PluginNonsense When the capture is not of its documented shape.
     */
    private function outcomeOf(array $order, PaymentCheckoutCompletion $completion): PaymentCheckoutResult
    {
        $capture = PayPalTranslation::captureOf($order);
        if ($capture === null) {
            throw new PluginNonsense('PayPal\'s answer to a capture holds no capture.');
        }
        $charge = PayPalTranslation::charge($capture, $completion->referenceId, $completion->amount, $this->clock->now());

        return new PaymentCheckoutResult($charge, $completion->saveMethod ? PayPalTranslation::vaultedOf($order) : null);
    }

    /**
     * A checkout PayPal turned down before anything was taken.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     * @param  ?string  $issue  PayPal's issue.
     */
    private function refusedCharge(PaymentCheckoutCompletion $completion, ?string $issue): PaymentCheckoutResult
    {
        return new PaymentCheckoutResult(PayPalTranslation::refusedCharge($completion->referenceId, $issue, $completion->amount, $this->clock->now()));
    }

    /**
     * Create an order of a checkout that charges: the one the payer approves with PayPal's button, or the
     * one the card fields attach a card to, which the vault keeps on success where the method is saved.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  string  $requestId  The idempotency key of the creation.
     * @param  string  $source  Its payment source: `paypal` or `card`.
     * @return PayPalResponse|Refusal The answer, which created it; a refusal with code `unavailable` when
     *                                PayPal was not asked, or turned the call away.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal made the order.
     */
    private function createOrder(PayPalSettings $settings, PaymentCheckoutRequest $request, string $requestId, string $source): PayPalResponse|Refusal
    {
        $paymentSource = new PaymentSource;
        if ($source === 'paypal') {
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
            $paymentSource->setPaypal($paypal);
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
            $paymentSource->setCard($card);
        }
        $amount = PayPalValues::amount($request->amount) ?? throw new \LogicException('The checkout\'s amount is held to what PayPal takes before it is begun.');
        $order = new OrderRequest(CheckoutPaymentIntent::CAPTURE, [self::purchaseUnit($request->referenceId, $request->description, $amount)]);
        $order->setPaymentSource($paymentSource);
        $response = $this->api->createOrder($settings, $order, $requestId);

        return $response instanceof Refusal || $response->succeeded() ? $response : $response->notDone('creating an order');
    }

    /**
     * Create a setup token of a checkout that only saves: the one the payer approves with PayPal's
     * button, which PayPal makes only with the checkout's ways back, or the one the card fields attach a
     * card to.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  string  $requestId  The idempotency key of the creation.
     * @param  string  $source  Its payment source: `paypal` or `card`.
     * @return PayPalResponse|Refusal The answer, which created it; a refusal with code `unavailable` when
     *                                PayPal was not asked, or turned the call away.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit, or does not say whether
     *                       PayPal made the setup token.
     */
    private function createSetup(PayPalSettings $settings, PaymentCheckoutRequest $request, string $requestId, string $source): PayPalResponse|Refusal
    {
        $paymentSource = new SetupTokenRequestPaymentSource;
        if ($source === 'paypal') {
            $paypal = new VaultPaypalWalletRequest;
            $paypal->setDescription(mb_substr($request->description, 0, self::DESCRIPTION_MAX_LENGTH));
            $paypal->setUsageType(UsageType::MERCHANT);
            $paypal->setCustomerType(PaypalPaymentTokenCustomerType::CONSUMER);
            $context = new VaultExperienceContext;
            $context->setReturnUrl(self::withState((string) $request->returnUrl, (string) $request->state));
            $context->setCancelUrl(self::withState((string) $request->cancelUrl, (string) $request->state));
            // A setup token takes the vault's own actions, and PayPal refuses an order's PAY_NOW as an invalid value.
            $context->setUserAction(VaultUserAction::SETUP_NOW);
            $context->setShippingPreference(ExperienceContextShippingPreference::NO_SHIPPING);
            $paypal->setExperienceContext($context);
            $paymentSource->setPaypal($paypal);
        } else {
            $paymentSource->setCard(self::cardSetup($request));
        }
        $response = $this->api->createSetupToken($settings, new SetupTokenRequest($paymentSource), $requestId);

        return $response instanceof Refusal || $response->succeeded() ? $response : $response->notDone('creating a setup token');
    }

    /**
     * The card of the setup token the card fields attach a card to. Where the checkout gives a way back,
     * the check of the card's bank is asked for where the rules of the card's region ask it, with the
     * checkout's ways back, its state added, as the addresses of that check: PayPal keeps a setup token
     * that asks for the check and names no such address `CREATED` once the card is attached, and refuses
     * to make it into a payment token until both are given. Given no way back, it asks for no check, as
     * PayPal's guide to saving a card with no purchase makes the setup token, with an empty card.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout.
     */
    public static function cardSetup(PaymentCheckoutRequest $request): SetupTokenRequestCard
    {
        $card = new SetupTokenRequestCard;
        if ($request->givesReturn()) {
            $card->setVerificationMethod(VaultCardVerificationMethod::SCA_WHEN_REQUIRED);
            $context = new VaultCardExperienceContext;
            $context->setReturnUrl(self::withState((string) $request->returnUrl, (string) $request->state));
            $context->setCancelUrl(self::withState((string) $request->cancelUrl, (string) $request->state));
            $card->setExperienceContext($context);
        }

        return $card;
    }

    /**
     * Read every order or setup token begun before under a reference: whether PayPal still has both of the
     * last checkout, so the payer can go on with it, or a refusal where one may hold the payment already.
     *
     * @param  PayPalSettings  $settings  The settings.
     * @param  non-empty-list<array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}>  $begun  The checkouts, in the order begun.
     * @return bool|Refusal Whether the last is still open; a refusal with code `invalidArgument` where one is
     *                      approved, completed or holds a capture, and `unavailable` where one could not be read.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit.
     */
    private function stillOpen(PayPalSettings $settings, array $begun): bool|Refusal
    {
        $open = false;
        foreach ($begun as $kept) {
            // A checkout kept before it had the card fields' twin is drawn now with both, so it is begun again.
            $open = $kept['card'] !== null;
            foreach (self::idsOf($kept) as $id) {
                $response = $kept['type'] === 'order' ? $this->api->getOrder($settings, $id) : $this->api->getSetupToken($settings, $id);
                if ($response instanceof Refusal) {
                    return $response;
                }
                if ($response->notFound()) {
                    $open = false;

                    continue;
                }
                if (! $response->succeeded()) {
                    return $response->unavailable('reading a checkout');
                }
                $status = $response->body['status'] ?? null;
                if (in_array($status, ['APPROVED', 'COMPLETED', 'VAULTED', 'TOKENIZED'], true) || PayPalTranslation::captureOf($response->body) !== null) {
                    return self::invalidArgument('A checkout begun under this reference was approved or holds the payment, so no other is begun.');
                }
                $open = $open && $status !== 'VOIDED';
            }
        }

        return $open;
    }

    /**
     * How PayPal's window is shown for the button's order, and where PayPal's script sends the whole page
     * back to, with the checkout's state added, where the checkout gives a way back.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout.
     */
    private static function experience(PaymentCheckoutRequest $request): PaypalWalletExperienceContext
    {
        $context = new PaypalWalletExperienceContext;
        if ($request->givesReturn()) {
            $context->setReturnUrl(self::withState((string) $request->returnUrl, (string) $request->state));
            $context->setCancelUrl(self::withState((string) $request->cancelUrl, (string) $request->state));
        }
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
     * stored credential that says the merchant started it with a method used before. A card's also says
     * whether the charge is one of a series on a fixed interval, `RECURRING`, or not, `UNSCHEDULED`. A PayPal
     * account's says neither, since it must match how the account was saved, which named no pattern.
     *
     * @param  string  $type  The type of the method, `card` or `paypal`.
     * @param  string  $vaultId  The vault's id for the method.
     * @param  bool  $recurring  Whether the charge is one of a series on a fixed interval.
     */
    private static function savedCapture(string $type, #[\SensitiveParameter] string $vaultId, bool $recurring): OrderCaptureRequest
    {
        $source = new OrderCaptureRequestPaymentSource;
        if ($type === 'card') {
            $stored = new CardStoredCredential(PaymentInitiator::MERCHANT, $recurring ? StoredPaymentSourcePaymentType::RECURRING : StoredPaymentSourcePaymentType::UNSCHEDULED);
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
     * @param  string  $url  The address, as the frontend registered it.
     * @param  string  $state  The state.
     */
    public static function withState(string $url, string $state): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'state='.rawurlencode($state);
    }

    /**
     * PayPal's id for an order or a setup token it made for a checkout.
     *
     * @param  PayPalResponse|Refusal  $response  PayPal's answer to making it, which made it, or the refusal.
     *
     * @throws PluginNonsense When the answer names no id.
     */
    private function made(PayPalResponse|Refusal $response): string|Refusal
    {
        if ($response instanceof Refusal) {
            return $response;
        }

        return PayPalValues::id($response->body['id'] ?? null) ?? throw new PluginNonsense('PayPal\'s answer to a new checkout names no id.');
    }

    /**
     * The checkouts begun under a reference, in the order they were begun; none when nothing is.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     * @return list<array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}>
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
                || ! is_int($kept['amount'] ?? null) || ! is_string($kept['currency'] ?? null) || ! is_bool($kept['saveMethod'] ?? null)
                || ! is_string($kept['wayBack'] ?? null)) {
                continue;
            }
            // A checkout kept before it had two was one id: PayPal's page's where it had a way back, the card fields' otherwise.
            $twins = array_key_exists('card', $kept)
                ? ['paypal' => is_string($kept['paypal'] ?? null) ? $kept['paypal'] : null, 'card' => is_string($kept['card']) ? $kept['card'] : null]
                : ($kept['wayBack'] === CheckoutFields::WAY_BACK ? ['paypal' => null, 'card' => $kept['id']] : ['paypal' => $kept['id'], 'card' => null]);
            $begun[] = ['type' => $kept['type'], 'id' => $kept['id'], ...$twins, 'amount' => $kept['amount'], 'currency' => $kept['currency'], 'saveMethod' => $kept['saveMethod'], 'wayBack' => $kept['wayBack']];
        }

        return $begun;
    }

    /**
     * PayPal's ids for the orders among checkouts begun.
     *
     * @param  list<array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}>  $begun  The checkouts.
     * @return list<string>
     */
    private static function orderIds(array $begun): array
    {
        $ids = [];
        foreach ($begun as $kept) {
            if ($kept['type'] === 'order') {
                $ids = [...$ids, ...self::idsOf($kept)];
            }
        }

        return $ids;
    }

    /**
     * PayPal's ids for a checkout begun: the button's, then the card fields'.
     *
     * @param  array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
     * @return list<string>
     */
    private static function idsOf(array $kept): array
    {
        return array_values(array_filter([$kept['paypal'], $kept['card']], static fn (?string $id): bool => $id !== null));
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
            return CheckoutFields::WAY_BACK;
        }

        return hash('sha256', (string) json_encode([$request->returnUrl, $request->cancelUrl, $request->state]));
    }

    /**
     * PayPal's id for what the payer approved, where the entry is of a checkout kept; null for any other.
     * The plugin's script names the checkout's id and the id PayPal approved
     * ({@see CheckoutFields::approvedIn()}). A payer PayPal's script sent the whole page away comes back
     * with a query, only from the button's order or setup token, which alone was given the ways back: an
     * order's return names the order as `token`, which it must. PayPal's guide to saving an account names
     * no setup token on the return, so a setup token's return is bound by the checkout's state alone, and
     * one that names a setup token as `approval_token_id` must name this one.
     *
     * @param  array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
     * @param  array<array-key, mixed>  $entry  The script's entry, or the query.
     */
    private static function approvedIn(array $kept, array $entry): ?string
    {
        if (array_key_exists('checkout', $entry)) {
            return CheckoutFields::approvedIn($kept['type'], $kept['id'], self::idsOf($kept), $entry);
        }
        if ($kept['wayBack'] === CheckoutFields::WAY_BACK || $kept['paypal'] === null) {
            return null;
        }
        if ($kept['type'] === 'order') {
            return ($entry['token'] ?? null) === $kept['paypal'] ? $kept['paypal'] : null;
        }

        return ! array_key_exists('approval_token_id', $entry) || $entry['approval_token_id'] === $kept['paypal'] ? $kept['paypal'] : null;
    }

    /**
     * Whether a checkout kept was begun for an amount and a saving.
     *
     * @param  array{type: string, id: string, paypal: ?string, card: ?string, amount: int, currency: string, saveMethod: bool, wayBack: string}  $kept  The checkout.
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
     * @param  IncomingWebhook  $call  The call, as it arrived or as stored.
     */
    private static function isLegacy(IncomingWebhook $call): bool
    {
        return ! SignedNoticeProof::isSigned($call) && str_starts_with(strtolower(trim((string) $call->contentType)), 'application/x-www-form-urlencoded');
    }

    /**
     * Read one page of the account's withdrawals over a period, each as a payout with the payments, refunds
     * and fees it carried ({@see PayPalReading}).
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        return $this->noted(self::PAYOUTS, $this->reading->settlements($request, $this->settings()));
    }

    /**
     * Read one page of the payments PayPal took over a period for the subscriptions it runs itself
     * ({@see PayPalSubscriptionPayments}).
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listSubscriptionPayments(PaymentPeriodRequest $request): PaymentSubscriptionPaymentPage|Refusal
    {
        return $this->noted(self::SUBSCRIPTION_PAYMENTS, $this->subscriptionPayments->read($request, $this->settings()));
    }

    /**
     * No details of itself beyond what its page shows of its settings.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function details(): array
    {
        return [];
    }

    /**
     * The readings PayPal last refused until an admin acts, each with PayPal's words on what to change, as
     * kept when they were refused.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        $problems = [];
        foreach ([self::PAYOUTS => 'Payouts can\'t be read', self::SUBSCRIPTION_PAYMENTS => 'Subscription payments can\'t be read'] as $reading => $title) {
            $kept = $this->context->store->get(self::PROBLEM_KEY.$reading);
            if (is_array($kept) && is_string($kept['detail'] ?? null) && is_int($kept['at'] ?? null)) {
                $problems[] = new PluginProblem($title, $kept['detail'], new \DateTimeImmutable('@'.$kept['at']));
            }
        }

        return $problems;
    }

    /**
     * Keep a reading PayPal refused until an admin acts, so the plugin's page says so, and forget it once
     * the same reading answers; any other refusal changes nothing kept.
     *
     * @template T of PaymentSettlementPage|PaymentSubscriptionPaymentPage|Refusal
     *
     * @param  string  $reading  Which reading: {@see PAYOUTS} or {@see SUBSCRIPTION_PAYMENTS}.
     * @param  T  $read  What the reading answered.
     * @return T The same.
     */
    private function noted(string $reading, PaymentSettlementPage|PaymentSubscriptionPaymentPage|Refusal $read): PaymentSettlementPage|PaymentSubscriptionPaymentPage|Refusal
    {
        if (! $read instanceof Refusal) {
            if ($this->context->store->get(self::PROBLEM_KEY.$reading) !== null) {
                $this->context->store->forget(self::PROBLEM_KEY.$reading);
            }
        } elseif ($read->code === RefusalCode::SettingsNeeded) {
            $this->context->store->put(self::PROBLEM_KEY.$reading, ['detail' => $read->message, 'at' => $this->clock->now()->getTimestamp()]);
        }

        return $read;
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
    private static function invalidArgument(string $why): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'PayPal cannot be asked that.', $why);
    }
}
