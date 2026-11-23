<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Hardware\TabletCheckIns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/tablet/{eventId}/checkIns/{eventCheckInId}/signatureRequests`: Sign {title}, at a
 * check-in tablet, for a check-in that waits to sign (docs/design.md HW-11, AGR-6): makes a request to
 * sign the first document left by a code, with the press's idempotency key, and opens the tablet's signing page for it
 * ({@see TabletCheckIns::startSigning()}); a refusal goes back to the class's screen in the server's words.
 */
final readonly class MakeTabletSignatureRequest
{
    /**
     * @param  TabletCheckIns  $checkIns  The tablet's presses.
     */
    public function __construct(private TabletCheckIns $checkIns) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $eventCheckInId  The check-in, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $eventCheckInId): RedirectResponse
    {
        return $this->checkIns->startSigning($eventId, $eventCheckInId, FormInput::text($request, IdempotencyKeys::FIELD));
    }
}
