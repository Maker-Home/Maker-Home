<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Sessions\RosterActions;
use App\Support\Admin\FormInput;
use App\Support\Hardware\TabletCheckIns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/tablet/scan` and `POST /hardware/tablet/{sessionId}/agreements/scan`: a code scanned at
 * "Sign an agreement" on a check-in tablet, by its camera or by a desk scanner typing into the field
 * (docs/design.md HW-11, HW-12, AGR-5): makes a request to sign the first agreement the tablet's place
 * asks of the person whose badge or session pass it is, and opens the tablet's signing page, or goes back
 * to the screen with the answer ({@see TabletCheckIns::scanToSign()}). The code is passed on and kept
 * nowhere (App\Support\SecretFields).
 */
final readonly class ScanToSignAtTablet
{
    /**
     * @param  TabletCheckIns  $checkIns  The tablet's presses.
     */
    public function __construct(private TabletCheckIns $checkIns) {}

    /**
     * The scan.
     *
     * @param  Request  $request  The form, with the code scanned.
     * @param  ?string  $sessionId  The class whose "Sign an agreement" it was scanned at, from the path; null for the tablet's own page.
     */
    public function __invoke(Request $request, ?string $sessionId = null): RedirectResponse
    {
        return $this->checkIns->scanToSign($sessionId, FormInput::text($request, RosterActions::CREDENTIAL));
    }
}
