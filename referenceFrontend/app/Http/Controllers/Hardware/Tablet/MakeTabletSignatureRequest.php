<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Hardware\TabletCheckIns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/tablet/{sessionId}/check-ins/{checkInId}/signature-requests`: Sign on the answer of a
 * check-in that waits to sign, which makes a request to sign the first document left by a code, with the
 * press's idempotency key, and opens the tablet's signing page for it (HW-11, AGR-6).
 *
 * A refusal goes back to the session's screen in the server's words.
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
     */
    public function __invoke(Request $request, string $sessionId, string $checkInId): RedirectResponse
    {
        return $this->checkIns->startSigning($sessionId, $checkInId, FormInput::text($request, IdempotencyKeys::FIELD));
    }
}
