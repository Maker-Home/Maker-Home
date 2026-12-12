<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ClaimingOrderType;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerAdjustmentType;
use App\ApiClient\LedgerExternalMethod;
use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerInvoiceType;
use App\ApiClient\LedgerLineState;
use App\ApiClient\LedgerPaymentMethod;
use App\ApiClient\LedgerPayoutOrderState;
use App\ApiClient\Money;
use App\ApiClient\PaymentDisputeState;
use App\ApiClient\PaymentFailureReason;
use App\ApiClient\PaymentReportsRefundState;
use App\ApiClient\PaymentsChargeState;
use App\ApiClient\PaymentStatus;
use App\ApiClient\PurchaseState;
use App\ApiClient\PurchaseType;
use App\Enums\Tone;

/**
 * The words of the admin's money screens (docs/design.md PAY-5, PAY-10, PAY-11, PAY-16): an amount as
 * money reads, and each state, method and type the ledger answers in a treasurer's words. Every amount on
 * those screens is drawn by {@see self::money()}, so it reads `$50.00` and never a count of minor units. A value
 * a newer server sends that this frontend does not know is read as its key in words ({@see Words::of()}).
 */
final class MoneyWords
{
    /**
     * An amount as money reads: `$50.00`, below nothing `-$5.00`, and for a currency with no sign of its
     * own here the amount and its code. It is the one way these screens draw an amount.
     *
     * @param  Money  $money  The amount in minor units, as the API gives it.
     */
    public static function money(Money $money): string
    {
        return MembershipWords::money($money);
    }

    /**
     * Whether an amount is nothing.
     *
     * @param  Money  $money  The amount.
     */
    public static function isNothing(Money $money): bool
    {
        return $money->amount === 0;
    }

    /**
     * How a payment was made.
     *
     * @param  LedgerPaymentMethod|string  $method  The payment's method.
     */
    public static function method(LedgerPaymentMethod|string $method): string
    {
        return match ($method) {
            LedgerPaymentMethod::Plugin => 'Card or online',
            LedgerPaymentMethod::Cash => 'Cash',
            LedgerPaymentMethod::Check => 'Check',
            LedgerPaymentMethod::Transfer => 'Bank transfer',
            default => Words::of($method),
        };
    }

    /**
     * How money changes hands outside the system: a payment recorded by hand, or a credit paid out.
     *
     * @param  LedgerExternalMethod|string  $method  The method.
     */
    public static function externalMethod(LedgerExternalMethod|string $method): string
    {
        return match ($method) {
            LedgerExternalMethod::Cash => 'Cash',
            LedgerExternalMethod::Check => 'Check',
            LedgerExternalMethod::Transfer => 'Bank transfer',
            default => Words::of($method),
        };
    }

    /**
     * Where an invoice stands.
     *
     * @param  LedgerInvoiceState|string  $state  Its state, as the API works it out.
     */
    public static function invoiceState(LedgerInvoiceState|string $state): string
    {
        return match ($state) {
            LedgerInvoiceState::Open => 'Unpaid',
            LedgerInvoiceState::PartPaid => 'Partially paid',
            LedgerInvoiceState::Paid => 'Paid',
            LedgerInvoiceState::Void => 'Void',
            default => Words::of($state),
        };
    }

    /**
     * The tone of the status for where an invoice stands.
     *
     * @param  LedgerInvoiceState|string  $state  Its state.
     * @param  bool  $overdue  Whether something on it is owed past its due day, which is drawn as a warning.
     */
    public static function invoiceTone(LedgerInvoiceState|string $state, bool $overdue = false): Tone
    {
        if ($overdue) {
            return Tone::Danger;
        }

        return match ($state) {
            LedgerInvoiceState::Paid => Tone::Success,
            LedgerInvoiceState::PartPaid => Tone::Warning,
            default => Tone::Neutral,
        };
    }

    /**
     * Where an invoice came from.
     *
     * @param  LedgerInvoiceType|string  $type  Its type.
     */
    public static function invoiceType(LedgerInvoiceType|string $type): string
    {
        return match ($type) {
            LedgerInvoiceType::Renewal => 'Renewal',
            LedgerInvoiceType::Joining => 'Joining',
            LedgerInvoiceType::Checkout => 'Purchase',
            LedgerInvoiceType::PlanChange => 'Plan change',
            LedgerInvoiceType::ByHand => 'Manual',
            LedgerInvoiceType::Registration => 'Event registration',
            default => Words::of($type),
        };
    }

    /**
     * Where a line of an invoice stands.
     *
     * @param  LedgerLineState|string  $state  The line's state.
     */
    public static function lineState(LedgerLineState|string $state): string
    {
        return match ($state) {
            LedgerLineState::Open => 'Unpaid',
            LedgerLineState::PartPaid => 'Partially paid',
            LedgerLineState::Paid => 'Paid',
            LedgerLineState::Void => 'Void',
            LedgerLineState::Credit => 'Credit',
            default => Words::of($state),
        };
    }

    /**
     * What a line of an invoice is for.
     *
     * @param  InvoiceLineType|string  $type  The line's type.
     */
    public static function lineType(InvoiceLineType|string $type): string
    {
        return match ($type) {
            InvoiceLineType::MembershipTerm => 'Membership dues',
            InvoiceLineType::ItemTerm => 'Recurring item',
            InvoiceLineType::ClassSeat => 'Class seat',
            InvoiceLineType::MaterialsFee => 'Materials fee',
            InvoiceLineType::Donation => 'Donation',
            InvoiceLineType::Fee => 'Fee',
            InvoiceLineType::PlanChangeCredit => 'Credit for a plan change',
            InvoiceLineType::PlanChangeCharge => 'Charge for a plan change',
            default => Words::of($type),
        };
    }

    /**
     * A void or an amount waived.
     *
     * @param  LedgerAdjustmentType|string  $type  The adjustment's type.
     */
    public static function adjustmentType(LedgerAdjustmentType|string $type): string
    {
        return match ($type) {
            LedgerAdjustmentType::Void => 'Voided',
            LedgerAdjustmentType::Waive => 'Waived',
            default => Words::of($type),
        };
    }

    /**
     * Where a charge stands.
     *
     * @param  PaymentsChargeState|string  $state  The charge's state.
     */
    public static function chargeState(PaymentsChargeState|string $state): string
    {
        return match ($state) {
            PaymentsChargeState::Ordered => 'Not sent yet',
            PaymentsChargeState::Sending => 'Sent, with no answer yet',
            PaymentsChargeState::Pending => 'Waiting for the payment company',
            PaymentsChargeState::Succeeded => 'Paid',
            PaymentsChargeState::Failed => 'Failed',
            PaymentsChargeState::Dropped => 'Not charged',
            default => Words::of($state),
        };
    }

    /**
     * Whether a charge is still waiting for its outcome: not sent, sent or pending.
     *
     * @param  PaymentsChargeState|string  $state  The charge's state.
     */
    public static function chargeWaits(PaymentsChargeState|string $state): bool
    {
        return in_array($state, [PaymentsChargeState::Ordered, PaymentsChargeState::Sending, PaymentsChargeState::Pending], true);
    }

    /**
     * The tone of a charge's status: success where it was paid, danger where it failed, warning while it
     * waits, neutral for the rest.
     *
     * @param  PaymentsChargeState|string  $state  The charge's state.
     */
    public static function chargeTone(PaymentsChargeState|string $state): Tone
    {
        return match (true) {
            $state === PaymentsChargeState::Succeeded => Tone::Success,
            $state === PaymentsChargeState::Failed => Tone::Danger,
            self::chargeWaits($state) => Tone::Warning,
            default => Tone::Neutral,
        };
    }

    /**
     * Where an order to give money back stands.
     *
     * @param  PaymentReportsRefundState|string  $state  The order's state.
     */
    public static function refundState(PaymentReportsRefundState|string $state): string
    {
        return match ($state) {
            PaymentReportsRefundState::AwaitingConfirmation => 'Waiting for your confirmation',
            PaymentReportsRefundState::Lapsed => 'Never confirmed, and too old to confirm now',
            PaymentReportsRefundState::Ordered => 'Confirmed, not sent yet',
            PaymentReportsRefundState::Sending => 'Sent, with no answer yet',
            PaymentReportsRefundState::Pending => 'Waiting for the payment company',
            PaymentReportsRefundState::Succeeded => 'Refunded',
            PaymentReportsRefundState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a refund order's status: success where the money went back, danger where it failed,
     * warning while it waits for a confirmation or the payment company, neutral for the rest.
     *
     * @param  PaymentReportsRefundState|string  $state  The order's state.
     */
    public static function refundTone(PaymentReportsRefundState|string $state): Tone
    {
        return match ($state) {
            PaymentReportsRefundState::Succeeded => Tone::Success,
            PaymentReportsRefundState::Failed => Tone::Danger,
            PaymentReportsRefundState::AwaitingConfirmation, PaymentReportsRefundState::Ordered, PaymentReportsRefundState::Sending, PaymentReportsRefundState::Pending => Tone::Warning,
            default => Tone::Neutral,
        };
    }

    /**
     * Whether a refund has been sent to the payment company and waits for its answer: sent, or pending.
     * Whether it has waited too long is the server's to say, as the order's `stuck`.
     *
     * @param  PaymentReportsRefundState|string  $state  The order's state.
     */
    public static function refundSent(PaymentReportsRefundState|string $state): bool
    {
        return in_array($state, [PaymentReportsRefundState::Sending, PaymentReportsRefundState::Pending], true);
    }

    /**
     * Why a charge or a refund failed, as a sentence.
     *
     * @param  PaymentFailureReason|string  $reason  The reason.
     */
    public static function failure(PaymentFailureReason|string $reason): string
    {
        return match ($reason) {
            PaymentFailureReason::TryAgainLater => 'The card was declined for now. It may work later.',
            PaymentFailureReason::NeverWorks => 'The card will never work: it is closed, reported lost or refused for good.',
            PaymentFailureReason::PayerMustAct => 'The payer must act first: confirm the payment with their bank, or update an expired card.',
            PaymentFailureReason::ProviderFault => 'The payment company had a fault on its side.',
            default => Words::of($reason).'.',
        };
    }

    /**
     * What a later report of the payment company said, which disagrees with how a charge or a refund was
     * settled here, as a sentence.
     *
     * @param  PaymentStatus|string  $outcome  What the report said.
     * @param  bool  $refund  Whether it is about a refund, and not a charge.
     */
    public static function reported(PaymentStatus|string $outcome, bool $refund): string
    {
        $what = $refund ? 'this refund' : 'this charge';

        return match ($outcome) {
            PaymentStatus::Succeeded => 'A later report from the payment company says '.$what.' went through, which is not how it was settled here.',
            PaymentStatus::Pending => 'A later report from the payment company says '.$what.' is still waiting, which is not how it was settled here.',
            PaymentStatus::Failed => 'A later report from the payment company says '.$what.' failed, which is not how it was settled here.',
            default => 'A later report from the payment company disagrees with how '.$what.' was settled here.',
        };
    }

    /**
     * Where a dispute stands.
     *
     * @param  PaymentDisputeState|string  $state  The dispute's state.
     */
    public static function disputeState(PaymentDisputeState|string $state): string
    {
        return match ($state) {
            PaymentDisputeState::Opened => 'Open',
            PaymentDisputeState::Won => 'Won',
            PaymentDisputeState::Lost => 'Lost',
            default => Words::of($state),
        };
    }

    /**
     * The tone of the status for where a dispute stands.
     *
     * @param  PaymentDisputeState|string  $state  The dispute's state.
     */
    public static function disputeTone(PaymentDisputeState|string $state): Tone
    {
        return match ($state) {
            PaymentDisputeState::Opened => Tone::Warning,
            PaymentDisputeState::Won => Tone::Success,
            PaymentDisputeState::Lost => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * Whether a dispute keeps its payment from being refunded here: open or lost (PAY-11).
     *
     * @param  PaymentDisputeState|string  $state  The dispute's state.
     */
    public static function disputeStopsRefunds(PaymentDisputeState|string $state): bool
    {
        return $state === PaymentDisputeState::Opened || $state === PaymentDisputeState::Lost;
    }

    /**
     * Where an order to pay credit out stands.
     *
     * @param  LedgerPayoutOrderState|string  $state  The order's state.
     */
    public static function payoutState(LedgerPayoutOrderState|string $state): string
    {
        return match ($state) {
            LedgerPayoutOrderState::Waiting => 'Waiting for your confirmation',
            LedgerPayoutOrderState::Confirmed => 'Paid out',
            LedgerPayoutOrderState::Lapsed => 'Never confirmed, and too old to confirm now',
            default => Words::of($state),
        };
    }

    /**
     * What a purchase buys.
     *
     * @param  PurchaseType|string  $type  The purchase's type.
     */
    public static function purchaseType(PurchaseType|string $type): string
    {
        return match ($type) {
            PurchaseType::EventRegistration => 'A place at an event',
            PurchaseType::Membership => 'A membership',
            default => Words::of($type),
        };
    }

    /**
     * Where a purchase stands.
     *
     * @param  PurchaseState|string  $state  The purchase's state.
     */
    public static function purchaseState(PurchaseState|string $state): string
    {
        return match ($state) {
            PurchaseState::Open => 'Not finished yet',
            PurchaseState::Completed => 'Given',
            PurchaseState::Expired => 'Expired before it was paid',
            PurchaseState::Canceled => 'Canceled by the buyer',
            PurchaseState::Unfulfilled => 'Paid, and not given',
            default => Words::of($state),
        };
    }

    /**
     * The type of the order that claimed a use of a discount code.
     *
     * @param  ClaimingOrderType|string  $type  The order's type.
     */
    public static function claimingOrderType(ClaimingOrderType|string $type): string
    {
        return match ($type) {
            ClaimingOrderType::Purchase => 'Purchase',
            ClaimingOrderType::EventRegistration => 'Registration',
            default => Words::of($type),
        };
    }
}
