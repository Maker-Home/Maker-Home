<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TextConsents;

use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Http\Requests\TextConsents\GiveTextConsentRequest;
use App\Http\Resources\Messages\NotificationTextConsent;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentRepository;
use App\Support\Refusal;

/**
 * Record a person's consent to texts (docs/design.md MSG-9, ADM-10): at their own number for messages,
 * which was confirmed as theirs, with the version of the wording they were shown, which is kept with the
 * consent. The person gives it themselves, in the portal: a screen an admin hands over to them gives
 * none, since consent to texts is not one of its forms (ADM-10, SEC-33). A consent they held at
 * another number, or for another wording, is withdrawn by it; the same consent given again changes
 * nothing, so the call may be repeated.
 */
final readonly class GiveTextConsent
{
    /**
     * @param  TextConsentRepository  $consents  The consents.
     */
    public function __construct(private TextConsentRepository $consents) {}

    /**
     * Give it.
     *
     * @param  GiveTextConsentRequest  $request  The number and the wording's version.
     * @param  Person  $personId  The person the path named, whose consent it is.
     * @return NotificationTextConsent|Refusal A refusal with code `phoneNotConfirmed` for a number that is
     *                                         not the person's own number for messages confirmed as theirs;
     *                                         `consentWordingChanged` for a version of the wording that is
     *                                         not the current one.
     */
    public function __invoke(GiveTextConsentRequest $request, Person $personId): NotificationTextConsent|Refusal
    {
        $consent = $this->consents->give($personId, $request->phone(), $request->wordingVersion(), NotificationTextConsentPlace::Portal);
        if ($consent instanceof Refusal) {
            return $consent;
        }

        return NotificationTextConsent::of($personId->publicId(), $consent->wording, $consent->wording_version, $consent, $this->consents->findNumber($personId) !== null);
    }
}
