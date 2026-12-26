<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Notifications\PhoneConfirmationState;
use App\Support\PublicId;

/**
 * Where confirming a person's phone number stands, as the API gives it (SEC-14, MSG-9):
 * their number for messages in full form, as texts go to it; whether it is confirmed as theirs and texts
 * reach it; and when the code just asked for stops working. Never the code.
 */
#[Example(['phone' => '+18135550142', 'confirmed' => false, 'codeExpiresAt' => '2030-05-04T18:40:00Z'])]
final readonly class NotificationPhoneConfirmation implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  Whose number it is; not a field.
     * @param  string  $phone  The number, in full form: a plus, the country code and the digits.
     * @param  bool  $confirmed  Whether the number is confirmed as the person's and is not on the list of
     *                           numbers that stopped working. Once it is, consent to texts may be given at it.
     * @param  ?\DateTimeInterface  $codeExpiresAt  When the code texted at this call's asking stops working;
     *                                              null when no code was asked, because the number is confirmed already.
     */
    public function __construct(
        private PublicId $personId,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public string $phone,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] #[Derived] public bool $confirmed,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public ?\DateTimeInterface $codeExpiresAt,
    ) {}

    /**
     * The answer for where it stands.
     *
     * @param  PublicId  $personId  Whose number it is.
     * @param  PhoneConfirmationState  $state  Where it stands.
     */
    public static function of(PublicId $personId, PhoneConfirmationState $state): self
    {
        return new self($personId, $state->phone, $state->confirmed, $state->codeExpiresAt);
    }

    /**
     * The person whose number it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
