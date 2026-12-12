<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TextConsents;

use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Http\Resources\Messages\NotificationTextConsent;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentRepository;

/**
 * Withdraw a person's consent to texts (docs/design.md MSG-9): no text is sent to them from then on, the
 * next message of a sequence included. The person withdraws their own; an admin who may withdraw it for
 * them can too. The consent is kept, ended, as evidence; with none standing nothing changes, so the call
 * may be repeated.
 */
final readonly class WithdrawTextConsent
{
    /**
     * @param  TextConsentRepository  $consents  The consents.
     */
    public function __construct(private TextConsentRepository $consents) {}

    /**
     * Withdraw it.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): NotificationTextConsent
    {
        $this->consents->withdraw($personId, NotificationTextConsentEnding::Withdrawn);

        return NotificationTextConsent::of($personId->publicId(), $this->consents->wording(), $this->consents->wordingVersion(), null, false);
    }
}
