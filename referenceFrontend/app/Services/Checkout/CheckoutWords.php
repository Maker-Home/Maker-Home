<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\CheckoutsCheckout;
use App\ApiClient\CheckoutsState;
use App\ApiClient\PaymentFailureReason;
use App\ApiClient\PaymentsChargeState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;

/**
 * The plain words a paying page says about a payment (docs/design.md PAY-16, D222, SEC-12): why one did
 * not go through, said as what to do about it, and the two ways public checkout can stand that stop a
 * payment before it starts, paused and asking one more check. A failure reason is the system's own word,
 * and a person reads these sentences in its place.
 */
final class CheckoutWords
{
    /** The page's sentence while checkout is paused. */
    public const string PAUSED = 'Payments cannot be accepted here just now. Nothing was charged. Please try again later.';

    /**
     * The page's sentence while checkout asks one more check first and the page cannot draw the check the
     * server gave ({@see ChallengePages}), so it says so and draws no button.
     */
    public const string CHALLENGED = 'Payments here need one more check before they start, and this page cannot show that check yet. Nothing was charged. Please try again later.';

    /** The sentence when nobody can be paid through here. */
    public const string NO_WAY_TO_PAY = 'No way to pay is set up here yet, so this cannot be paid online. Please ask an admin.';

    /** The sentence when the way to pay chosen is no longer offered for this payment. */
    public const string NOT_OFFERED = 'That way to pay is no longer offered here. Nothing was charged. Choose a way to pay and try again.';

    /** The sentence when more than one way to pay is offered for this payment and the press chose none. */
    public const string NOT_CHOSEN = 'Choose how to pay.';

    /** The sentence when a payment did not go through, for no reason the company gave. */
    public const string NOT_TAKEN = 'The payment did not go through, and nothing was charged. You can try again.';

    /**
     * Why a payment did not go through, as what to do about it.
     *
     * @param  PaymentFailureReason|string|null  $reason  The reason the API gave; a string for one this
     *                                                    frontend does not know, null for none.
     */
    public static function failed(PaymentFailureReason|string|null $reason): string
    {
        return match ($reason) {
            PaymentFailureReason::TryAgainLater => 'The card was declined for now, as it may be when funds are short today. Nothing was charged. Try again later, or use another card.',
            PaymentFailureReason::NeverWorks => 'The card was declined and will not work for this payment. Nothing was charged. Use another card.',
            PaymentFailureReason::PayerMustAct => 'Your bank declined the card and asks you to contact them. Nothing was charged. Call the number on the back of the card, or use another card.',
            PaymentFailureReason::CompanyFault => 'The payment company could not process the payment just now. Nothing was charged. Try again in a few minutes.',
            default => self::NOT_TAKEN,
        };
    }

    /**
     * What to do next where a purchase's checkout was refused because of where the purchase stands (its
     * discount code no longer holds, or what it costs changed since the checkout began, which the API
     * answers `nothingOwed` for a purchase), said
     * under the API's own sentence, beside the way back to the purchase's page; null for a refusal the
     * API's sentence says all of, or that is not about the purchase.
     *
     * @param  ?RefusalCode  $code  The refusal's code; null for one this frontend does not know.
     */
    public static function purchaseNext(?RefusalCode $code): ?string
    {
        return match ($code) {
            RefusalCode::PurchaseExpired => 'Nothing was charged. Go back to start again.',
            RefusalCode::AgreementNeeded => 'Nothing was charged. Go back to read and sign it, then pay.',
            RefusalCode::AccountExists => 'Nothing was charged. Sign in, then join as yourself from your home page.',
            RefusalCode::AlreadyMember, RefusalCode::StillDependedOn => 'Nothing was charged.',
            RefusalCode::PaymentUnderWay => 'Do not pay again. Wait a few minutes, then go back and look.',
            RefusalCode::CodeRefused => 'Nothing was charged. Go back and remove the discount code, then pay.',
            RefusalCode::NothingOwed => 'Nothing was charged. Go back to see what it costs now, then pay.',
            default => null,
        };
    }

    /**
     * Whether a checkout is still waiting on the payment company: its entry is in, and it is not settled.
     *
     * @param  CheckoutsCheckout  $checkout  The checkout as it was read.
     */
    public static function waiting(CheckoutsCheckout $checkout): bool
    {
        return $checkout->state === CheckoutsState::Pending;
    }

    /**
     * Whether a charge is still waiting on the payment company.
     *
     * @param  PaymentsChargeState|string  $state  The charge's state as it was read.
     */
    public static function chargeWaiting(PaymentsChargeState|string $state): bool
    {
        return in_array($state, [PaymentsChargeState::Ordered, PaymentsChargeState::Sending, PaymentsChargeState::Pending], true);
    }

    /**
     * The refusal a paying page shows where no payment plugin takes a checkout now, in the form of the
     * API's own refusals.
     */
    public static function noWayToPay(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::PluginNotOffered->value,
            self::NO_WAY_TO_PAY,
            'listPaymentPlugins answered no plugin that fits.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }

    /**
     * The refusal a paying page shows where the way to pay the person chose is no longer offered for the
     * checkout's use, in the form of the API's own refusals: nothing is started, and the page draws the
     * ways offered now.
     */
    public static function notOffered(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::PluginNotOffered->value,
            self::NOT_OFFERED,
            'listPaymentPlugins no longer offers the plugin chosen.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }

    /**
     * The refusal a paying page shows where more than one way to pay is offered for the checkout's use and
     * the press chose none, as a press from a page drawn before a second one was offered does: nothing is
     * started, and the page draws the ways offered now for the person to choose.
     */
    public static function notChosen(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::Malformed->value,
            self::NOT_CHOSEN,
            'listPaymentPlugins offers more than one plugin, and the press chose none.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }

    /**
     * The refusal a paying page shows while public checkout is paused, or asks a check it cannot show, in
     * the form of the API's own refusals.
     *
     * @param  bool  $paused  True while paused, false while a check is asked.
     */
    public static function guardRefusal(bool $paused): Refusal
    {
        return new Refusal(new RefusalError(
            ($paused ? RefusalCode::CheckoutPaused : RefusalCode::ChallengeNeeded)->value,
            $paused ? self::PAUSED : self::CHALLENGED,
            $paused ? 'Public checkout is paused.' : 'Public checkout asks a challenge, and the frontend draws none.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }
}
