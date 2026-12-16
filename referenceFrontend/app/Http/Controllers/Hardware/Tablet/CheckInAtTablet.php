<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Hardware\TabletCheckIns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/tablet/{sessionId}/registrations/{registrationId}/check-in`: a name pressed among the
 * matches at a check-in tablet (docs/design.md HW-11, EVT-9): checks that person in with the press's
 * idempotency key, and goes back to the class's screen with the answer, the name's field and its
 * matches cleared ({@see TabletCheckIns::byName()}).
 */
final readonly class CheckInAtTablet
{
    /**
     * @param  TabletCheckIns  $checkIns  The tablet's presses.
     */
    public function __construct(private TabletCheckIns $checkIns) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $sessionId  The class, from the path.
     * @param  string  $registrationId  The registration, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        return $this->checkIns->byName($sessionId, $registrationId, FormInput::text($request, IdempotencyKeys::FIELD));
    }
}
