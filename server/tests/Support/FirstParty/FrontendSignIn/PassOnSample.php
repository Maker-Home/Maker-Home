<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use Illuminate\Http\Request;

/**
 * A first-party operation that takes the key alone, in the layer's one transaction, and keeps a value in
 * the browser's session.
 *
 * The first-party step's tests call it to see what a call passed on is seen as; it answers that, and counts
 * the call in the browser's session.
 */
final readonly class PassOnSample
{
    /** The session key the sample keeps a count of its calls under. */
    public const string COUNT = 'sample.passOnCount';

    /**
     * @param  PassedCalls  $calls  What the call was seen as.
     */
    public function __construct(private PassedCalls $calls) {}

    /**
     * What the call was seen as; the browser's session counts the call.
     *
     * @param  Request  $request  The call.
     */
    public function __invoke(Request $request): PassedCall
    {
        $session = $request->session();
        $count = $session->get(self::COUNT);
        $session->put(self::COUNT, (is_int($count) ? $count : 0) + 1);

        return $this->calls->of($request);
    }
}
