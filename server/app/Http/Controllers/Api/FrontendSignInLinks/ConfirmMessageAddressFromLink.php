<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Http\Requests\FrontendSignInLinks\ConfirmMessageAddressFromLinkRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\LinkActOutcome;

/**
 * Confirm an address typed for a person's messages from the link sent to it, which the browser opened on
 * a first-party frontend (SEC-14, NTF-7, SEC-32, API-13). The press uses the link up
 * and confirms the address, in any browser, signed in or not, since the link shows only that its owner
 * receives there; it signs nobody in. An address changed since the link was sent is not confirmed. An
 * address another person signs in with is confirmed for nobody, and the press is answered as any other,
 * so nobody learns who else is on file. The answer is 204 with no body.
 *
 * A second press from the same browser moments later is answered as the first (SEC-20). The press names
 * the opening its page showed: where another link was opened in the browser since, it is refused
 * `anotherLinkOpened` and nothing is changed. A browser in which no such link works, or whose link names a
 * person who may not sign in now or an address since changed, is answered `linkNotWorking`. The
 * operation keeps its own transactions, as the press opens its own.
 */
final readonly class ConfirmMessageAddressFromLink
{
    /**
     * @param  SignInFlows  $flows  Presses the link.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Confirm it.
     *
     * @param  ConfirmMessageAddressFromLinkRequest  $request  The opening pressed, on the browser's session.
     * @return null|Refusal No body; a refusal with code `anotherLinkOpened` or `linkNotWorking`.
     */
    public function __invoke(ConfirmMessageAddressFromLinkRequest $request): ?Refusal
    {
        $outcome = $this->flows->confirmMessageAddress($request, $request->openingId());

        return $outcome instanceof LinkActOutcome ? null : $outcome;
    }
}
