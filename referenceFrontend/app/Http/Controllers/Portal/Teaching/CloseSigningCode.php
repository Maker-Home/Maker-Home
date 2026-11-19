<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingSignatureRequests;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * `DELETE /portal/teaching/{eventId}/meetings/{meetingId}/signingCode`: Close of the code to sign on a
 * class's card (docs/design.md AGR-6, POR-12): forgets the code kept for the card's panel, and goes back
 * to the card at the meeting ({@see TeachingSignatureRequests::close()}). It calls nothing: the code runs
 * out by itself.
 */
final readonly class CloseSigningCode
{
    /**
     * @param  TeachingSignatureRequests  $signing  The roster's signature requests.
     * @param  UrlGenerator  $urls  The card's address.
     */
    public function __construct(
        private TeachingSignatureRequests $signing,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     */
    public function __invoke(string $eventId, string $meetingId): RedirectResponse
    {
        return $this->signing->close($eventId, $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]));
    }
}
