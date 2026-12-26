<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyRefusals;
use Illuminate\Http\Request;

/**
 * A first-party operation that takes the key alone, keeps a value in the browser's session and then
 * refuses `signInNeeded`: for the tests that the step keeps no session a call that failed opened, and
 * keeps what a call on a known browser left whatever it answered.
 *
 * It exists only for the tests.
 */
final readonly class KeepAndRefuseSample
{
    /** The session key the sample keeps a value under. */
    public const string KEPT = 'sample.kept';

    /**
     * @param  PassedCalls  $calls  What the call was seen as, which a call that is not refused would answer.
     */
    public function __construct(private PassedCalls $calls) {}

    /**
     * Keep a value, and refuse.
     *
     * @param  Request  $request  The call.
     */
    public function __invoke(Request $request): PassedCall|RefusalResponse
    {
        $request->session()->put(self::KEPT, true);
        if ($request->session()->has(self::KEPT)) {
            return new RefusalResponse(FirstPartyRefusals::signInNeeded());
        }

        return $this->calls->of($request);
    }
}
