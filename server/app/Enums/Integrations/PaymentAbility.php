<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentChargeMadeElsewhereReader;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentMethodAdopter;
use App\Contracts\Capabilities\PaymentMethodReceiver;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PaymentSubscriptionEnder;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentReader;
use App\Contracts\Capabilities\PaymentTransactionReporter;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of a {@see PaymentInterface} (docs/design.md INT-4, section 8.2). An ability that
 * adds calls is a PHP interface of its own, which a plugin that declares the ability also implements
 * ({@see interface()}); the others say what a call of the contract itself may be asked, or what the
 * plugin reports through its incoming calls. The core asks for the ability, never for the plugin.
 */
enum PaymentAbility: string implements PluginAbility
{
    /** It charges a saved method with the payer away, as a renewal is charged. */
    case ChargesSavedMethod = 'chargesSavedMethod';

    /** It lists the saved methods that already exist in the payment company's account, a page at a time, so they can be adopted (MIG-12). */
    case AdoptsSavedMethods = 'adoptsSavedMethods';

    /** It authorizes an amount without taking it, and takes or releases it later. */
    case AuthorizesWithoutCapture = 'authorizesWithoutCapture';

    /** It refunds part of a charge, as well as the whole of it. */
    case RefundsInPart = 'refundsInPart';

    /** It refunds a charge its payment company made before this system, which an import brought and which the payment company knows only by its own id, and reads such a charge by that id first (PAY-10, D217). */
    case RefundsChargesMadeElsewhere = 'refundsChargesMadeElsewhere';

    /** It takes a payment from a bank account as well as from a card. */
    case BankDebit = 'bankDebit';

    /** It receives saved methods another payment company hands over to its own, and reads one by its new token (PAY-48). */
    case ReceivesHandedOverMethods = 'receivesHandedOverMethods';

    /** It reports what the payment company paid out and the fees it kept, a period at a time. */
    case ReportsSettlements = 'reportsSettlements';

    /** It reports disputes of its charges through its incoming calls. */
    case ReportsDisputes = 'reportsDisputes';

    /** Its payment company updates an expired card of a saved method by itself, and it reports the new hints through its incoming calls (PAY-20). */
    case UpdatesExpiredCards = 'updatesExpiredCards';

    /** It reports, through its incoming calls, the subscriptions the payment company runs itself (section 8.8). */
    case ReportsSubscriptions = 'reportsSubscriptions';

    /** It ends a subscription the payment company runs itself when asked (PAY-59, MIG-14). */
    case EndsSubscriptions = 'endsSubscriptions';

    /** It reports the payments taken at the payment company outside this system, such as at its own register (section 8.9). */
    case ReportsOutsidePayments = 'reportsOutsidePayments';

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
            self::AdoptsSavedMethods => PaymentMethodAdopter::class,
            self::AuthorizesWithoutCapture => PaymentAuthorizer::class,
            self::ReceivesHandedOverMethods => PaymentMethodReceiver::class,
            self::ReportsSettlements => PaymentSettlementReporter::class,
            self::ReportsOutsidePayments => PaymentOutsideReporter::class,
            self::ReportsTransactions => PaymentTransactionReporter::class,
            self::ReadsSubscriptionPayments => PaymentSubscriptionPaymentReader::class,
            self::EndsSubscriptions => PaymentSubscriptionEnder::class,
            self::RefundsChargesMadeElsewhere => PaymentChargeMadeElsewhereReader::class,
            self::ChargesSavedMethod, self::RefundsInPart, self::BankDebit, self::ReportsDisputes, self::UpdatesExpiredCards, self::ReportsSubscriptions => null,
        };
    }
}
