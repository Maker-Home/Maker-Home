<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendPasskeys;

use App\Http\Resources\FrontendPasskeys\PasskeySetUp;
use App\Models\People\Person;
use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Services\SignInPages\SignIns;
use Illuminate\Http\Request;

/**
 * Begin setting up a passkey or security key through a first-party frontend (docs/design.md SEC-2,
 * SEC-59, R274, API-13): the options the browser's WebAuthn call takes to make one, for the frontend's own
 * address, leaving out the passkeys the person has there already.
 *
 * The set-up waits in the browser the handle names, for the sign-in session it is signed in to, for ten
 * minutes, and is answered once by `registerPasskey` from that browser; one begun before it, of either
 * kind, is replaced. A passkey made here belongs to the frontend's address and works only there. The
 * fresh proof is asked each time, so each new set of options is begun with one.
 */
final readonly class BeginPasskeySetUp
{
    /**
     * @param  PasskeySetUpFlows  $setUps  Begins the set-up.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     */
    public function __construct(
        private PasskeySetUpFlows $setUps,
        private SignIns $signIns,
    ) {}

    /**
     * Begin it.
     *
     * @param  Request  $request  The call, with the browser's session the handle names.
     * @param  Person  $personId  The person the path named, whom the caller reaches: the caller.
     *
     * @throws \LogicException When the browser is signed in to no session, which the first-party step never lets through.
     */
    public function __invoke(Request $request, Person $personId): PasskeySetUp
    {
        $session = $this->signIns->current() ?? throw new \LogicException('The first-party step lets a call with a token through only for a browser signed in to its session.');

        return PasskeySetUp::of($this->setUps->begin($request, $session));
    }
}
