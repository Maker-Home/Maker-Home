<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecurity;

use App\Http\Requests\FrontendSecurity\RequestOwnSignInAddressChangeRequest;
use App\Models\People\Person;
use App\Services\SignInPages\SignInAddressRequests;
use App\Services\SignInPages\SignInAddressUndos;
use App\Services\SignInPages\SignInLinkLimits;
use App\Services\SignInPages\SignIns;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Ask to change one's own sign-in address (docs/design.md MEM-21, SEC-14, SEC-16, SEC-21, R95, R241), as
 * the server's own security page asks it. A link is sent to the new address, and the address changes only
 * once that link is opened there, naming this browser's sign-in session, which is kept when the person's
 * other sessions end; the old address is then told, and given a link that undoes the change. The change
 * asks a fresh proof each time, and for a person who has a password the proof is given only with the
 * password in use beside it.
 *
 * The answer is the same for any address, one another person signs in with included, and past the day's
 * number of a person's own asks, when nothing is sent: so it never tells who is on file. While the undo of
 * the person's last own change can still be pressed, a further one is refused `undoPending`, with the
 * moment it may be asked again, and nothing is sent. Links to the new address are held to the numbers of
 * links to one address a minute, an hour and a day, as the page's are, and past them the answer is
 * `overLimit` with `Retry-After`. Only the person themselves asks it, from the browser signed in to the
 * session their token names; any other person's id is answered as not found by the layer, before the input or the proof is looked at.
 */
final readonly class RequestOwnSignInAddressChange
{
    /**
     * @param  SignInAddressUndos  $undos  Whether the undo of the person's last own change can still be pressed.
     * @param  SignInLinkLimits  $linkLimits  The numbers of links to one address.
     * @param  SignInAddressRequests  $addressRequests  Asks the new address to confirm.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to, which the link names.
     */
    public function __construct(
        private SignInAddressUndos $undos,
        private SignInLinkLimits $linkLimits,
        private SignInAddressRequests $addressRequests,
        private SignIns $signIns,
    ) {}

    /**
     * Ask it.
     *
     * @param  RequestOwnSignInAddressChangeRequest  $request  The new address.
     * @param  Person  $personId  The person the path named, whom the caller reaches: the person signed in,
     *                            since only the relationship `own` gives the permission and the first-party
     *                            step holds the browser to the session the token names.
     * @return RefusalResponse|Refusal|null A refusal with code `undoPending` while the undo of the last own
     *                                      change can still be pressed; the answer `overLimit`, with
     *                                      `Retry-After`, past the numbers of links to the new address.
     *
     * @throws \LogicException When no browser is signed in, which the first-party step never lets through.
     */
    public function __invoke(RequestOwnSignInAddressChangeRequest $request, Person $personId): RefusalResponse|Refusal|null
    {
        $session = $this->signIns->current() ?? throw new \LogicException('The first-party step passes this operation only for a browser signed in to the session the token names.');
        $pending = $this->undos->ownChangeRefusal($personId);
        if ($pending !== null) {
            return $pending;
        }
        $address = $request->address();
        $overLimit = $this->linkLimits->byTarget($request, $address);
        if ($overLimit !== null) {
            return $overLimit;
        }
        $this->addressRequests->askOwn($personId, $address, $session);

        return null;
    }
}
