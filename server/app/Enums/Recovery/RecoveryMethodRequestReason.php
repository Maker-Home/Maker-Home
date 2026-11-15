<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

/**
 * Why a person is asked to save a payment method while nothing is owed (docs/design.md PAY-49, MIG-5,
 * PAY-59): each is asked the same way, by a message that leads to the portal's payment page, where the
 * person signs in, and never by a link that saves a method by itself (R178).
 */
enum RecoveryMethodRequestReason: string
{
    /** The payment company their saved method is at is being left, and saves nothing new (INT-15). */
    case PluginClosing = 'pluginClosing';

    /** Their card could not be taken over from the membership system the organization moved off (MIG-5). */
    case CardNotTakenOver = 'cardNotTakenOver';

    /** They pay by a subscription the payment company runs itself, and are invited to move (PAY-59). */
    case LegacySubscriber = 'legacySubscriber';
}
