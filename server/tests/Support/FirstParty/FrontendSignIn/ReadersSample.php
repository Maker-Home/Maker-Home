<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use App\Services\SignInPages\SignIns;
use App\Support\SecondFactor\PasskeyOrigin;
use Illuminate\Http\Request;

/**
 * A first-party operation that takes the key alone and answers what the parts that read the first-party
 * step's request attributes by name find on its call: the address a passkey is checked for, and the
 * device a sign-in is shown as.
 *
 * It exists only for the tests.
 */
final readonly class ReadersSample
{
    /**
     * @param  PasskeyOrigin  $passkeys  The address a passkey ceremony is made for.
     * @param  SignIns  $signIns  The sign-ins, which name the device.
     */
    public function __construct(
        private PasskeyOrigin $passkeys,
        private SignIns $signIns,
    ) {}

    /**
     * What the readers found.
     *
     * @param  Request  $request  The call.
     */
    public function __invoke(Request $request): ReadersSeen
    {
        return new ReadersSeen($this->passkeys->origin(), $this->signIns->deviceOf($request));
    }
}
