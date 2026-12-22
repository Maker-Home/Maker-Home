<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ExternalCharges;
use App\Contracts\Capabilities\ExternalPaymentReports;
use App\Contracts\Capabilities\PaymentAuthorization;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\SavedMethodImport;
use App\Contracts\Capabilities\SavedMethodListing;
use App\Contracts\Capabilities\SettlementReports;
use App\Contracts\Capabilities\SubscriptionCancellation;
use App\Contracts\Capabilities\SubscriptionPaymentReports;
use App\Contracts\Capabilities\TransactionReports;

/**
 * The optional abilities of a {@see PaymentInterface} (INT-4, docs/design.md section 8.2). An ability that
 * adds calls is a PHP interface of its own, which a plugin that declares the ability also implements
 * ({@see interface()}); the others say what a call of the contract itself may be asked, or what the
 * plugin reports through its incoming calls. The core asks for the ability, never for the plugin.
 */
enum PaymentAbility: string implements PluginAbility
{
    /** It charges a saved method with the payer away, as a renewal is charged. */
    case ChargesPaymentMethods = 'chargesPaymentMethods';

    /** It lists the saved methods that already exist in the payment company's account, a page at a time, so they can be adopted (MIG-12). */
    case ListsSavedMethods = 'listsSavedMethods';

    /** It authorizes an amount without taking it, and takes or releases it later. */
    case AuthorizesWithoutCapture = 'authorizesWithoutCapture';

    /** It refunds part of a charge, as well as the whole of it. */
    case RefundsInPart = 'refundsInPart';

    /** It refunds a charge its payment company made before this system, which an import brought and which the payment company knows only by its own id, and reads such a charge by that id first (PAY-10, D217). */
    case RefundsExternalCharges = 'refundsExternalCharges';

    /** It takes a payment from a bank account as well as from a card. */
    case BankDebit = 'bankDebit';

    /** It receives saved methods another payment company hands over to its own, and reads one by its new token (PAY-48). */
    case ImportsSavedMethods = 'importsSavedMethods';

    /** It reports what the payment company paid out and the fees it kept, a period at a time. */
    case ReportsSettlements = 'reportsSettlements';

    /** It reports disputes of its charges through its incoming calls. */
    case ReportsDisputes = 'reportsDisputes';

    /** Its payment company updates an expired card of a saved method by itself, and it reports the new hints through its incoming calls (PAY-20). */
    case UpdatesExpiredCards = 'updatesExpiredCards';

    /** It reports, through its incoming calls, the subscriptions the payment company runs itself (section 8.8). */
    case ReportsSubscriptions = 'reportsSubscriptions';

    /** It ends a subscription the payment company runs itself when asked (PAY-59, MIG-14). */
    case CancelsSubscriptions = 'cancelsSubscriptions';

    /** It reports the payments taken at the payment company outside this system, such as at its own register (section 8.9). */
    case ReportsExternalPayments = 'reportsExternalPayments';

    /** It lists the charges and refunds its payment company made over a period, one by one, a period at a time (PAY-14). */
    case ReportsTransactions = 'reportsTransactions';

    /** It reads the payments the payment company took over a period for the subscriptions it runs itself, each by the subscription's own id (MIG-35). It only reads. */
    case ReadsSubscriptionPayments = 'readsSubscriptionPayments';

    /**
     * The PHP interface of the calls this ability adds, which a plugin that declares it implements; null for
     * an ability that adds no call.
     *
     * @return ?class-string
     */
    public function interface(): ?string
    {
        return match ($this) {
            self::ListsSavedMethods => SavedMethodListing::class,
            self::AuthorizesWithoutCapture => PaymentAuthorization::class,
            self::ImportsSavedMethods => SavedMethodImport::class,
            self::ReportsSettlements => SettlementReports::class,
            self::ReportsExternalPayments => ExternalPaymentReports::class,
            self::ReportsTransactions => TransactionReports::class,
            self::ReadsSubscriptionPayments => SubscriptionPaymentReports::class,
            self::CancelsSubscriptions => SubscriptionCancellation::class,
            self::RefundsExternalCharges => ExternalCharges::class,
            self::ChargesPaymentMethods, self::RefundsInPart, self::BankDebit, self::ReportsDisputes, self::UpdatesExpiredCards, self::ReportsSubscriptions => null,
        };
    }
}
