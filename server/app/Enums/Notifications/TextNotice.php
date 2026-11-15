<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * The notifications the system itself may send by text, and no other (docs/design.md MSG-9, D94): a
 * payment problem that email did not fix, a waitlist place that must be confirmed soon, and a closure of
 * the building; and beside those three the code that confirms a phone number, which goes only to the
 * number being confirmed and only when its owner asks for it. Each case's value is the key the part that sends it declares it under in the catalogue
 * of notifications. A notification of any other key that names the text channel is refused when the
 * application boots, and is never sent a text.
 *
 * The payment problem is declared by the recovery part; the other two belong to the events of a later
 * phase (R170), so they stand here before their notices do.
 */
enum TextNotice: string
{
    /** A payment problem that email did not fix (PAY-23). */
    case PaymentProblem = 'recovery.paymentProblem';

    /** A place on a waitlist that has to be confirmed soon (EVT-31). */
    case WaitlistPlace = 'events.waitlistPlace';

    /** A closure of the building (EVT-27). */
    case Closure = 'events.closure';

    /** The code that confirms a phone number, sent to that number at its owner's asking (SEC-14, MSG-9). */
    case PhoneConfirmationCode = 'notifications.phoneConfirmationCode';

    /**
     * Whether a notification's key is one of the three.
     *
     * @param  string  $notificationKey  The key.
     */
    public static function allows(string $notificationKey): bool
    {
        return self::tryFrom($notificationKey) !== null;
    }
}
