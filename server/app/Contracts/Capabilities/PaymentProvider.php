<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Refusal;

/**
 * The `paymentProvider` capability (docs/design.md section 8.2, PAY-1 to PAY-4): takes payments, gives
 * them back and keeps saved methods at a payment company, and says where each stands in the system's own
 * terms. A provider acts when told and decides nothing (P14): what is owed, when and by whom is the
 * core's, and none of it is read back from a provider.
 *
 * No call takes or answers a card number, a security code or a bank account number (PAY-1): a payer types
 * those only into the provider's own fields or on its own page (PAY-2), and a saved method is the
 * provider's token with its hints (PAY-3). A charge and a refund each carry the system's own id, which the
 * provider keeps as its reference, and an idempotency key made from the row they serve, so a repeat moves
 * money once and a charge whose answer was lost is found by {@see readCharge()} with no id of the
 * provider's (PAY-16, R162). A repeat with the same key, after an answer that was lost, answers what the
 * first call did and never charges again, even where the payment company takes no key of its own: such a
 * provider reads by the reference first and acts only when it finds nothing.
 *
 * Its optional abilities are {@see PaymentProviderAbility}: charging a saved method and refunding in part
 * are calls of this contract that a provider without them refuses, and each ability that adds calls is an
 * interface of its own, which a provider that declares it also implements. Verifying and reading its
 * incoming calls is {@see WebhookReceiver}, which a provider that receives calls implements beside this;
 * a provider answers what those calls report in the {@see ProcessedCall} its processing returns, and the
 * worker hands them to the core's {@see PaymentReports} and {@see SubscriptionReports}. A provider is
 * handed neither seam, and one whose manifest names either is unfit.
 *
 * A refusal says the provider did nothing: it answers `unavailable` only when nothing was sent to the
 * payment company, or the company did nothing, and never when it cannot tell. A call it cannot tell the
 * outcome of (the company did not answer, or answered what it cannot read) throws, or runs past its time:
 * the core then holds the outcome as unknown and asks again with the same key, or reads the charge by its
 * reference, and never takes it as not done.
 *
 * The core is handed a provider only through its guarded wrapper, which keeps a late answer of a call
 * that acted, answers an outcome that is not known as {@see PaymentOutcomeUnknown}, and asks a provider
 * that is history only nothing but to refund and to read a charge.
 */
interface PaymentProvider extends Provider
{
    /** The contract's version (INT-12). */
    public const string VERSION = '1';

    /**
     * Begin a checkout: give the frontend what it needs to show the provider's fields, or the address to
     * send the payer to. Nothing is charged. A checkout begun and never completed runs out at the
     * provider by itself.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     * @return PaymentCheckoutStart|Refusal A refusal with code `malformed` for a redirect that was given
     *                                      no addresses; `unavailable` when the provider cannot begin it now.
     */
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart|Refusal;

    /**
     * Complete a checkout with what the payer's entry gave: make its charge, save its method, or both. A
     * repeat with the same key answers what the first did and charges once. It completes only the
     * checkout it began under the completion's reference and its own id, for the amount and the saving it
     * was begun with; a charge it makes is taken, never only held.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout as begun, and the payer's entry.
     * @return PaymentCheckoutOutcome|Refusal A refusal with code `malformed` for an entry it cannot read,
     *                                        for a checkout it never began or began otherwise, and for
     *                                        an entry of another checkout, which completes nothing;
     *                                        `unavailable` when nothing was done. A decline is an
     *                                        outcome, never a refusal.
     */
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal;

    /**
     * Charge a saved method with the payer away, taking the money. A repeat with the same key answers
     * what the first did and charges once. A method it no longer holds (removed, never saved there, or
     * gone at the company) is a failed charge with {@see PaymentFailureReason::NeverWorks}, kept under
     * the reference like any other.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     * @return PaymentCharge|Refusal A refusal with code `malformed` from a provider that does not declare
     *                               {@see PaymentProviderAbility::ChargesSavedMethod}; `unavailable` when
     *                               nothing was done. A decline is a failed charge, never a refusal.
     */
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal;

    /**
     * Give back all or part of a charge it took, to where it came from. A repeat under the same
     * reference answers the refund as it now stands, pending, succeeded or failed, and gives back once.
     * A refund of more than is left of the charge, after what was given back of it before, is a failed
     * refund with {@see PaymentFailureReason::NeverWorks}, and gives nothing back.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     * @return PaymentRefund|Refusal A refusal with code `malformed` for a part refund from a provider that
     *                               does not declare {@see PaymentProviderAbility::RefundsInPart};
     *                               `notFound` for a charge it did not take, a hold not captured
     *                               included; `unavailable` when nothing was done.
     */
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal;

    /**
     * Delete a saved method's token at the provider. Removing one it no longer has is done already, and
     * answers the same.
     *
     * @param  string  $token  The saved method's token.
     * @return true|Refusal A refusal with code `unavailable` when nothing was done.
     */
    public function removeMethod(#[\SensitiveParameter] string $token): true|Refusal;

    /**
     * Read a charge's state now, by the system's own id for it, for reconciliation and to find a charge
     * whose answer was lost (PAY-16).
     *
     * @param  string  $reference  The system's own id for the charge.
     * @return PaymentCharge|Refusal|null Null when the provider has no charge under that reference; a
     *                                    refusal with code `unavailable` when it cannot be asked now.
     */
    public function readCharge(string $reference): PaymentCharge|Refusal|null;
}
