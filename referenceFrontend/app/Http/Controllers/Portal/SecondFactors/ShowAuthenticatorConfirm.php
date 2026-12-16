<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/second-factors/authenticator-set-ups/{setUpId}`: the form that confirms an app with
 * its first code, drawn again after the API refused a code (docs/design.md SEC-2). The set-up still waits
 * at the server, but its secret is not here: it was shown once, on the page that answered the press that
 * began the set-up, and the frontend never kept it. So the page says to type the code the app shows now,
 * or to begin again. The code field is drawn empty; the name typed is put back.
 */
final readonly class ShowAuthenticatorConfirm
{
    /**
     * @param  Session  $session  What the refused form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $setUpId  The set-up's id, as beginAuthenticatorSetUp answered it.
     */
    public function __invoke(string $setUpId): Response
    {
        return new Response($this->views->make('portal.secondFactors.setUp', [
            'setUpId' => $setUpId,
            'secret' => null,
            'qrCode' => null,
            'expiresAt' => null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
