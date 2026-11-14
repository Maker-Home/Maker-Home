<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentMethodAdopter;
use App\Contracts\Capabilities\PaymentMethodReceiver;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PaymentSubscriptionEnder;
use App\Contracts\Capabilities\ProviderAbility;

/**
 * The optional abilities of a {@see PaymentProvider} (docs/design.md INT-4, section 8.2). An ability that
 * adds calls is an interface of its own, which a provider that declares the ability also implements
 * ({@see interface()}); the others say what a call of the contract itself may be asked, or what the
 * provider reports through its incoming calls. The core asks for the ability, never for the provider.
 */
enum PaymentProviderAbility: string implements ProviderAbility
{
    /** It charges a saved method with the payer away, as a renewal is charged. */
    case ChargesSavedMethod = 'chargesSavedMethod';

    /** It lists the saved methods that already exist in its account, a page at a time, so they can be adopted (MIG-12). */
    case AdoptsSavedMethods = 'adoptsSavedMethods';

    /** It authorizes an amount without taking it, and takes or releases it later. */
    case AuthorizesWithoutCapture = 'authorizesWithoutCapture';

    /** It refunds part of a charge, as well as the whole of it. */
    case RefundsInPart = 'refundsInPart';

    /** It takes a payment from a bank account as well as from a card. */
    case BankDebit = 'bankDebit';

    /** It receives saved methods another payment company hands over to it, and reads one by its new token (PAY-48). */
    case ReceivesHandedOverMethods = 'receivesHandedOverMethods';

    /** It reports what it paid out and the fees it kept, a period at a time. */
    case ReportsSettlements = 'reportsSettlements';

    /** It reports disputes of its charges through its incoming calls. */
    case ReportsDisputes = 'reportsDisputes';

    /** It updates an expired card of a saved method by itself, and reports the new hints through its incoming calls (PAY-20). */
    case UpdatesExpiredCards = 'updatesExpiredCards';

    /** It reports, through its incoming calls, the subscriptions it runs itself (section 8.8). */
    case ReportsSubscriptions = 'reportsSubscriptions';

    /** It ends a subscription it runs itself when asked (PAY-59, MIG-14). */
    case EndsSubscriptions = 'endsSubscriptions';

    /** It reports the payments taken at it outside this system, such as at its own register (section 8.9). */
    case ReportsOutsidePayments = 'reportsOutsidePayments';

    /**
     * The interface of the calls this ability adds, which a provider that declares it implements; null for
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
            self::EndsSubscriptions => PaymentSubscriptionEnder::class,
            self::ChargesSavedMethod, self::RefundsInPart, self::BankDebit, self::ReportsDisputes, self::UpdatesExpiredCards, self::ReportsSubscriptions => null,
        };
    }
}
