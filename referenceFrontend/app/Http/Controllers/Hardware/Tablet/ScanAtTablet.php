<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Sessions\RosterActions;
use App\Support\Admin\FormInput;
use App\Support\Hardware\TabletCheckIns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/tablet/{sessionId}/scan`: a code scanned at a check-in tablet, by its camera or by a desk
 * scanner typing into the field (docs/design.md HW-11, EVT-9): checks in the person the code is the
 * badge or the session pass of, and goes back to the class's screen with the answer
 * ({@see TabletCheckIns::scan()}). The code is passed on and kept nowhere (App\Support\SecretFields).
 */
final readonly class ScanAtTablet
{
    /**
     * @param  TabletCheckIns  $checkIns  The tablet's presses.
     */
    public function __construct(private TabletCheckIns $checkIns) {}

    /**
     * The scan.
     *
     * @param  Request  $request  The form, with the code scanned.
     * @param  string  $sessionId  The class, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        return $this->checkIns->scan($sessionId, FormInput::text($request, RosterActions::CREDENTIAL));
    }
}
