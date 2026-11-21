<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * The notifications the system itself may send by text, and no other (docs/design.md MSG-9, D94): a
 * payment problem that email did not fix, a later step of a case or the final notice before a membership's
 * grace ends, a waitlist place that must be confirmed soon, and a closure of the building, declared and
 * lifted; and beside those the code that confirms a phone number, which goes only to the number being
 * confirmed and only when its owner asks for it. Each case's value is the key the part that sends it
 * declares it under in the catalogue of notifications. A notification of any other key that names the text channel is refused when the
 * application boots, and is never sent a text.
 *
 * The payment problem and the final notice are declared by the recovery part, the waitlist place by the registrations part and
 * the closure's two by the closures part (R170).
 */
enum TextNotice: string
{
    /** A payment problem that email did not fix (PAY-23). */
    case PaymentProblem = 'recovery.paymentProblem';

    /**
     * The final notice before a membership's grace ends (PAY-23): a payment problem that email did not
     * fix, sent by text only while the recovery part's setting asks for it.
     */
    case FinalNotice = 'recovery.finalNotice';

    /** A place on a waitlist that has to be confirmed soon (EVT-31). */
    case WaitlistPlace = 'events.waitlistPlace';

    /** A closure of the building (EVT-27). */
    case Closure = 'events.closure';

    /** The lifting of a closure of the building, which announces the reopening (EVT-27). */
    case ClosureLifted = 'events.closureLifted';

    /** The code that confirms a phone number, sent to that number at its owner's asking (SEC-14, MSG-9). */
    case PhoneConfirmationCode = 'notifications.phoneConfirmationCode';

    /**
     * Whether a notification's key is one of them.
     *
     * @param  string  $notificationKey  The key.
     */
    public static function allows(string $notificationKey): bool
    {
        return self::tryFrom($notificationKey) !== null;
    }
}
