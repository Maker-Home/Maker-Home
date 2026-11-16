<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendPasskeys;

use App\Http\Resources\FrontendPasskeys\PasskeySetUp;
use App\Models\People\Person;
use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Services\SignInPages\SignIns;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Set up a passkey or security key (docs/design.md SEC-2, SEC-59, R274, API-13): a person begins setting
 * up one of their own through a first-party frontend, and is answered the options the browser's WebAuthn call takes to make one, for the frontend's own
 * address, leaving out the passkeys the person has there already.
 *
 * The set-up waits in the browser the handle names, for the sign-in session it is signed in to, for ten
 * minutes, and is answered once by `registerPasskey` from that browser; one begun before it, of either
 * type, is replaced. A passkey made here belongs to the frontend's address and works only there. The
 * reauthentication is asked each time, so each new set of options is begun with one.
 */
final readonly class BeginPasskeySetUp
{
    /**
     * @param  PasskeySetUpFlows  $setUps  Begins the set-up.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PasskeySetUpFlows $setUps,
        private SignIns $signIns,
        private ClockInterface $clock,
    ) {}

    /**
     * Begin it.
     *
     * @param  Request  $request  The call, with the browser's session the handle names.
     * @param  Person  $personId  The person the path named, whom the caller reaches: the caller.
     *
     * @throws \LogicException When the browser is signed in to no session, which the first-party step never lets through,
     *                         or the set-up just begun has no id, which it always has.
     */
    public function __invoke(Request $request, Person $personId): PasskeySetUp
    {
        $session = $this->signIns->current() ?? throw new \LogicException('The first-party step lets a call with a token through only for a browser signed in to its session.');

        $ceremony = $this->setUps->begin($request, $session);
        $setUpId = WaitingSetUp::idOf($request->session(), $session, CarbonImmutable::instance($this->clock->now())->utc()) ?? throw new \LogicException('A set-up just begun has an id.');

        return PasskeySetUp::of($setUpId, $ceremony);
    }
}
