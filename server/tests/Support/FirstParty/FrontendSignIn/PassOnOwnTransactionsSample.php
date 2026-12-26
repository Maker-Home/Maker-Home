<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use Illuminate\Http\Request;

/**
 * A first-party operation that takes the key alone and keeps its own transactions.
 *
 * It exists only for the tests.
 */
final readonly class PassOnOwnTransactionsSample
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
