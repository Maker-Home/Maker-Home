<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingSignatureRequests;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/checkIns/{eventCheckInId}/signatureRequests`:
 * Show code to sign and New code on a class's card, and Send of Email the link on a person's sheet
 * (docs/design.md AGR-6, POR-12): makes a signature request for the person waiting on the waiver, and goes
 * back to the card at the meeting, or to the sheet with a refusal of the email
 * ({@see TeachingSignatureRequests::make()}).
 */
final readonly class MakeSignatureRequest
{
    /**
     * @param  TeachingSignatureRequests  $signing  The roster's signature requests.
     * @param  UrlGenerator  $urls  The card's and the sheet's addresses.
     */
    public function __construct(
        private TeachingSignatureRequests $signing,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in that waits on the waiver.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId];

        return $this->signing->make($request, $eventId, $eventRegistrationId, $eventCheckInId, $this->urls->route('portal.teaching.meeting', $at),
            $this->urls->route('portal.teaching.person', [...$at, 'eventRegistrationId' => $eventRegistrationId]));
    }
}
