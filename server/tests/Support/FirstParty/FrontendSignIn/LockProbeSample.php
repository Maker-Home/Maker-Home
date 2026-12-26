<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Http\Request;
use Tests\Support\FirstParty\LockProbe;

/**
 * A first-party operation that takes the key alone and, while it runs, tries to take the lock on the
 * browser's session the handle it was called with names, as a second call on that handle would; it
 * keeps a value in the session, so the session is written after it.
 *
 * It exists only for the tests.
 */
final readonly class LockProbeSample
{
    /**
     * @param  LockProbe  $probe  Tries the lock.
     */
    public function __construct(private LockProbe $probe) {}

    /**
     * Whether the lock could be taken while the operation ran.
     *
     * @param  Request  $request  The call.
     */
    public function __invoke(Request $request): LockProbed
    {
        $request->session()->put(KeepAndRefuseSample::KEPT, true);

        return new LockProbed($this->probe->isFree((string) $request->headers->get(FirstPartyCall::HANDLE_HEADER)));
    }
}
