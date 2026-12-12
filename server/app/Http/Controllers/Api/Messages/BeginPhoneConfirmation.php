<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Resources\Messages\NotificationPhoneConfirmation;
use App\Models\People\Person;
use App\Services\Notifications\PhoneConfirmations;
use App\Support\Api\AddressDetails;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Text a code to a person's phone number for messages, to confirm that it is theirs (docs/design.md
 * SEC-14, MSG-9): the number as it is on record, in its full form, and no other. The person asks for it
 * themself, in the portal or on a screen handed over to them; it is answered before the text is sent,
 * with when the code stops working, and the code is never in the answer. A new code ends the one before.
 * A number that is confirmed already and is on no do-not-send list is answered as confirmed, and nothing
 * is sent.
 *
 * Asking is limited for the person and for the number, each an hour and a day, and for the address the
 * ask comes from, an hour, each a setting, beside the operation's own rate limit class, which counts the
 * caller and the person named. A repeat with the same idempotency key is answered as the first and sends
 * nothing more (API-4).
 */
final readonly class BeginPhoneConfirmation
{
    /**
     * @param  PhoneConfirmations  $confirmations  Asks for the code.
     */
    public function __construct(private PhoneConfirmations $confirmations) {}

    /**
     * Ask for it.
     *
     * @param  Request  $request  The call, which carries the caller's address.
     * @param  Person  $personId  The person the path named, whose number it is.
     * @return NotificationPhoneConfirmation|RefusalResponse|Refusal A refusal with code `noPhoneOnRecord`
     *                                                               where the person has no number for
     *                                                               messages; `channelUnsupported` for a
     *                                                               number that cannot be texted, or while
     *                                                               no text plugin is in use; the answer
     *                                                               `overLimit`, with `Retry-After`, past a
     *                                                               limit on asking.
     */
    public function __invoke(Request $request, Person $personId): NotificationPhoneConfirmation|RefusalResponse|Refusal
    {
        $asked = $this->confirmations->ask($personId, AddressDetails::of($request)->callerAddress());

        return $asked instanceof Refusal || $asked instanceof RefusalResponse ? $asked : NotificationPhoneConfirmation::of($personId->publicId(), $asked);
    }
}
