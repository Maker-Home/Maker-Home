<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware;

use App\ApiClient\Refusal;
use App\ApiClient\SetUpHardwareRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Hardware\HardwareApi;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\SetUpCode;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/setUp`: hand in the set-up code typed on this browser (setUpHardware, docs/design.md
 * HW-4, HW-13), with the frontend's key and the code alone, never the token of a person signed in through
 * the browser: the server reads nothing of a person to set hardware up. What was typed is put into the
 * code's one form first ({@see SetUpCode}), since the server normalizes nothing. The key the server
 * answers is kept for this browser ({@see HardwareKeys}), under a new session id, and the browser goes
 * to the hardware's page. A refusal goes back to the set-up page in
 * the server's words beside the field; the code is a secret, so it is never put back
 * (App\Support\SecretFields).
 */
final readonly class SetUpHardware
{
    /** The form's name on its page. */
    public const string FORM = 'setUpHardware';

    /**
     * @param  HardwareApi  $hardware  The client of the set-up, which carries no person's token.
     * @param  HardwareKeys  $keys  Where the key is kept.
     * @param  FormOutcome  $outcome  Where the browser goes when the API refuses.
     * @param  UrlGenerator  $urls  The addresses the browser is sent to.
     */
    public function __construct(
        private HardwareApi $hardware,
        private HardwareKeys $keys,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Hand the code in.
     *
     * @param  Request  $request  The form, with the code typed.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $typed = $request->input('code');
        // setUpHardware takes no idempotency key: a code works once, so a second hand-in of it is not found.
        $answer = $this->hardware->setUpClient()->setUpHardware(new SetUpHardwareRequest(SetUpCode::normalized(is_string($typed) ? $typed : '')));
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'setUpHardware', self::FORM, $this->urls->route('hardware.setUp'));
        }
        $this->keys->keep($answer);

        return new RedirectResponse($this->urls->route('hardware.show'), 303);
    }
}
