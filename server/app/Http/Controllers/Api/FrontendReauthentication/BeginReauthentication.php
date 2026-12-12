<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendReauthentication;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\FrontendReauthentication\BeginReauthenticationRequest;
use App\Http\Resources\FrontendReauthentication\BegunReauthentication;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\ReauthenticationWords;
use App\Services\SignInPages\SignInAccounts;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepOffer;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Begin a reauthentication in a first-party frontend's dialog (docs/design.md SEC-59, SEC-2, API-13, D200): the
 * frontend names the operation and the record, and is answered with what is about to be done, in the
 * server's own words, and the ways the person may confirm it is them.
 *
 * The reauthentication is asked with no address to come back to, on the sign-in session of the token in use, so it
 * is given only through this tag's operations, by the browser the handle names. Asked again for the same
 * operation and records while that reauthentication still waits, it answers the same reauthentication, with a new passkey
 * challenge where a passkey is offered, so a dialog drawn again after a wrong answer keeps its reauthentication.
 *
 * A person who has a second factor is offered only the ways that are one, as the server's step offers
 * them (a passkey only where one belongs to the frontend's address, the challenge kept in the browser's
 * session for its one answer); one who has none is offered their password, where they have one, and an
 * emailed link where a link may give the reauthentication, as the server's own reauthentication page offers them
 * ({@see Reauthenticating::waysFor()}). A reauthentication for a change of the person's own password or sign-in address
 * also asks the password in use of a person who has one, and the answer says so; such a reauthentication is not
 * offered a link, which never gives it ({@see Reauthenticating::linkProves()}).
 */
final readonly class BeginReauthentication
{
    /**
     * @param  ReauthenticationRepository  $reauthentications  Asks for the reauthentication.
     * @param  ReauthenticationWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves, while they may sign in.
     * @param  SecondFactorStep  $secondFactor  Whether the person proves with a second factor.
     * @param  SecondFactorChecks  $checks  The second-factor ways, and a passkey's challenge.
     * @param  Reauthenticating  $reauthenticating  The ways of a person who has no second factor, and whether the reauthentication also asks the password in use.
     */
    public function __construct(
        private ReauthenticationRepository $reauthentications,
        private ReauthenticationWords $words,
        private SignInAccounts $accounts,
        private SecondFactorStep $secondFactor,
        private SecondFactorChecks $checks,
        private Reauthenticating $reauthenticating,
    ) {}

    /**
     * Begin it.
     *
     * @param  BeginReauthenticationRequest  $request  The operation and its path parameters.
     * @return BegunReauthentication|Refusal A refusal with code `noReauthenticationAsked` for an operation that asks none,
     *                                       `invalidArgument` naming `pathParameters` when they are not exactly that
     *                                       operation's, and `signInNeeded` for a person who may no longer sign in.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(BeginReauthenticationRequest $request): BegunReauthentication|Refusal
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.mine.create is for a person: the permission step refuses a call without a token.');
        $reauthentication = $this->reauthentications->request($token, $request->operationId(), $request->pathParameters());
        if ($reauthentication instanceof Refusal) {
            return $reauthentication;
        }
        $person = $this->accounts->ofReauthentication($reauthentication);
        if ($person === null) {
            return FirstPartyRefusals::signInNeeded();
        }
        $ways = [];
        $options = null;
        $elsewhere = false;
        if ($this->secondFactor->getReauthenticationStep($reauthentication) !== null) {
            $offer = StepOffer::make($this->checks, $request->session(), Reauthenticating::STEP, $person);
            $ways = array_map(static fn (SecondFactorType $way): AuthenticationWay => AuthenticationWay::from($way->value), $offer->ways);
            $options = $offer->passkeyOptions === null ? null : self::byName($offer->passkeyOptions);
            $elsewhere = $offer->elsewhere;
        } else {
            $ways = array_map(static fn (SignInFactor $way): AuthenticationWay => AuthenticationWay::from($way->value), $this->reauthenticating->waysFor($reauthentication));
        }

        return new BegunReauthentication(
            $reauthentication->publicId(),
            $this->words->action($reauthentication),
            $this->words->records($reauthentication),
            $ways,
            $this->reauthenticating->asksPasswordInUse($reauthentication),
            $options,
            $elsewhere,
            $reauthentication->expires_at,
        );
    }

    /**
     * The passkey options as an object of named members, as the browser's passkey call takes them.
     *
     * @param  array<array-key, mixed>  $options  The options the challenge made.
     * @return array<string, mixed>
     */
    private static function byName(array $options): array
    {
        $named = [];
        foreach ($options as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }
}
