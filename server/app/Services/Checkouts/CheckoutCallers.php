<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Models\Checkouts\Checkout;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\ActedBy;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who calls a checkout's operations, as checkouts need it (docs/design.md SEC-12, SEC-28; decision 24 of
 * the plan): the checkout guard's attempt for a caller, counted by the caller's address and by the link a
 * payment comes through, which is the link's own id from the session its token names, so attempts through
 * one link are counted against it whichever exchange made the token; the person calling; and the reauthentication of
 * a checkout's secret. A wrong secret is written as a refused credential against the caller's address, and
 * answered exactly as a checkout that does not exist; the rate limit step counts that answer once, as a
 * failure of the operation's class.
 */
final readonly class CheckoutCallers
{
    /**
     * @param  SignInSessionRepository  $sessions  The session a token names.
     * @param  SinglePurposeLinkService  $links  The link a session was made by.
     * @param  PersonRepository  $people  The person calling.
     * @param  Checkouts  $checkouts  The secret's check.
     * @param  FailureLimit  $failures  Records a wrong secret.
     * @param  ActedByCaller  $actors  Who starts a checkout of invoices: the caller's person, or an integration key.
     */
    public function __construct(
        private SignInSessionRepository $sessions,
        private SinglePurposeLinkService $links,
        private PersonRepository $people,
        private Checkouts $checkouts,
        private FailureLimit $failures,
        private ActedByCaller $actors,
    ) {}

    /**
     * The checkout guard's attempt of a call. The payer is counted as a signed-in payer only where they are
     * the person signed in ({@see Caller::signedInPersonId()}), never for a token issued for one record,
     * such as a pay link's, which is counted by its address and its link. A caller who is somebody is never
     * asked a challenge ({@see Caller::isSomebody()}).
     *
     * @param  Request  $request  The call.
     * @param  ?Person  $ownPayer  The payer, where they pay their own invoice or save their own method; null otherwise.
     */
    public function attemptOf(Request $request, ?Person $ownPayer): CheckoutAttempt
    {
        $caller = Caller::of($request);
        $session = $caller->signInSessionId === null ? null : $this->sessions->find($caller->signInSessionId->value);
        $link = $session === null ? null : $this->links->linkOf($session);
        $signedIn = $caller->signedInPersonId()?->value;
        $payer = $ownPayer !== null && $signedIn === $ownPayer->public_id ? $ownPayer->public_id : null;

        return new CheckoutAttempt(AddressDetails::of($request)->callerAddress(), null, $link?->public_id, null, $payer, $caller->isSomebody(AddressDetails::of($request)));
    }

    /**
     * Whether the caller is somebody, never asked a challenge before a checkout ({@see Caller::isSomebody()}).
     *
     * @param  Request  $request  The call.
     */
    public function isSomebody(Request $request): bool
    {
        return Caller::of($request)->isSomebody(AddressDetails::of($request));
    }

    /**
     * The person calling; null for a caller with no person.
     *
     * @param  Request  $request  The call.
     */
    public function personOf(Request $request): ?Person
    {
        $caller = Caller::of($request);

        return $caller->personId === null ? null : $this->people->find($caller->personId->value);
    }

    /**
     * Who starts a checkout of invoices, as it records it: the person any token names, a pay link's and a
     * hand-over's among them, or an integration key that calls alone; null for a caller that is neither.
     *
     * @param  Request  $request  The call.
     */
    public function actorOf(Request $request): ?ActedBy
    {
        return $this->actors->of(Caller::of($request));
    }

    /**
     * Whether a call holds a checkout's secret: true, or the refusal `notFound`, as for a checkout that
     * does not exist, once the wrong secret is recorded.
     *
     * @param  Request  $request  The call.
     * @param  Checkout  $checkout  The checkout its path names.
     * @param  string  $secret  The secret sent.
     */
    public function proven(Request $request, Checkout $checkout, #[\SensitiveParameter] string $secret): true|Refusal
    {
        if ($this->checkouts->holdsSecret($checkout, $secret)) {
            return true;
        }
        $this->failures->recordRefusedCredential(AddressDetails::of($request)->callerAddress());

        return StandardRefusals::notFound();
    }
}
