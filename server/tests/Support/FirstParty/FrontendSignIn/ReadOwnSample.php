<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use Illuminate\Http\Request;

/**
 * A first-party operation that takes the person's token beside the key.
 *
 * The first-party step's tests call it to see that the person's token goes with the key; it answers what the
 * call was seen as.
 */
final readonly class ReadOwnSample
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
