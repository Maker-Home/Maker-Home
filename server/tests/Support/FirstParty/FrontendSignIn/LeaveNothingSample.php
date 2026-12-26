<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use Illuminate\Http\Request;

/**
 * A first-party operation that takes the key alone, answers, and leaves nothing in the browser's
 * session: for the tests that the step keeps no session such a call opened.
 *
 * It exists only for the tests.
 */
final readonly class LeaveNothingSample
{
    /**
     * @param  PassedCalls  $calls  What the call was seen as.
     */
    public function __construct(private PassedCalls $calls) {}

    /**
     * What the call was seen as.
     *
     * @param  Request  $request  The call.
     */
    public function __invoke(Request $request): PassedCall
    {
        return $this->calls->of($request);
    }
}
