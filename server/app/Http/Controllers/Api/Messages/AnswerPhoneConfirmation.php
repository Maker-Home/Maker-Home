<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\Messages\AnswerPhoneConfirmationRequest;
use App\Http\Resources\Messages\NotificationPhoneConfirmation;
use App\Models\People\Person;
use App\Services\Notifications\PhoneConfirmations;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Answer the code texted to a person's phone number (docs/design.md SEC-14, MSG-9, MSG-6, SEC-20): a
 * right answer marks the number confirmed as theirs, takes it off the do-not-send list and uses the code
 * up, after which consent to texts may be given at it. The code is a secret: it is taken only from a
 * first-party frontend, and is never logged, kept or answered.
 *
 * The answer is counted against the code before it is checked, outside any transaction, so the count
 * stands when the call is refused: the call keeps its own transactions. Five wrong answers end a code,
 * and each wrong one is also counted against the caller's address as a refused credential is; an address
 * past its number of those a minute is answered `overLimit`, with `Retry-After`, before its code is
 * looked at. Where no code stands and the number is confirmed already and on no list, it is answered as
 * confirmed, unchecked, so a second press does nothing.
 */
final readonly class AnswerPhoneConfirmation
{
    /**
     * @param  PhoneConfirmations  $confirmations  Checks the code.
     */
    public function __construct(private PhoneConfirmations $confirmations) {}

    /**
     * Answer it.
     *
     * @param  AnswerPhoneConfirmationRequest  $request  The code.
     * @param  Person  $personId  The person the path named, whose number it is.
     * @return NotificationPhoneConfirmation|RefusalResponse|Refusal A refusal with code `phoneCodeWrong`,
     *                                                               naming `code`, for a code that is not
     *                                                               the one texted; `phoneCodeRanOut` where
     *                                                               no code stands for the number on record
     *                                                               and it is not confirmed, or this wrong
     *                                                               answer was the code's last; the answer
     *                                                               `overLimit`, with `Retry-After`, for an
     *                                                               address past its number of refused
     *                                                               credentials.
     */
    public function __invoke(AnswerPhoneConfirmationRequest $request, Person $personId): NotificationPhoneConfirmation|RefusalResponse|Refusal
    {
        $answered = $this->confirmations->answer($personId, $request->code(), AddressFacts::of($request)->callerAddress());

        return $answered instanceof Refusal || $answered instanceof RefusalResponse ? $answered : NotificationPhoneConfirmation::of($personId->publicId(), $answered);
    }
}
