<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendReauthentication;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\FrontendReauthentication\AnswerReauthenticationRequest;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\SecurityReauthentications;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\WrongPasswords;
use App\Support\Api\RefusalResponse;
use App\Support\FrontendReauthentication\AskedReauthentication;
use App\Support\Refusal;
use App\Support\SecondFactorPages\KeptInBrowser;

/**
 * Give a reauthentication in a first-party frontend's dialog (docs/design.md SEC-59, SEC-2, R97, R128): with
 * the password, for a person who has no second factor, or with a code from an authenticator app, a
 * recovery code or a passkey, for one who has; and with the password in use beside a second factor
 * where beginning the reauthentication said it is asked. The reauthentication then counts for the action it was asked for.
 *
 * Only the browser signed in to the session that asked can give it, while it waits. Each guess is
 * counted before it is checked and stays counted when the call is refused, so the operation keeps its
 * own transactions. A reauthentication given by password gives the browser's session a new handle, which the
 * answer carries; one given with a second factor keeps it, and a second press of the same answer within
 * seconds is answered as the first, checking nothing again. A wrong answer is `invalidArgument` naming
 * `answer`, in the words of the way it came, since the person chose the way and naming it tells nobody
 * anything, or `passwordInUse` for the password in use.
 * Every rule of it is {@see Reauthenticating}'s.
 */
final readonly class AnswerReauthentication
{
    /**
     * @param  Reauthenticating  $reauthenticating  Checks the answer and gives the reauthentication.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  SecurityReauthentications  $security  What their password guesses are counted against.
     * @param  WrongPasswords  $wrongPasswords  How long a wait after wrong passwords still runs.
     */
    public function __construct(
        private Reauthenticating $reauthenticating,
        private SignInAccounts $accounts,
        private SecurityReauthentications $security,
        private WrongPasswords $wrongPasswords,
    ) {}

    /**
     * Give it.
     *
     * @param  AnswerReauthenticationRequest  $request  The way, the answer and the password in use.
     * @param  AskedReauthentication  $reauthenticationId  The reauthentication the path named, which the caller's session asked for.
     * @return RefusalResponse|Refusal|null Null once it is given; otherwise a refusal with code `invalidArgument`
     *                                      for a wrong answer, `overLimit` while guesses are held,
     *                                      `passwordTooShort` for a right password shorter than the
     *                                      account now asks, `secondFactorNeeded` for a password from a
     *                                      person who has a second factor, `signInNeeded` for a reauthentication
     *                                      that waits on another sign-in session, and `notFound` for one
     *                                      that no longer waits.
     *
     * @throws \LogicException When the flow answers a reauthentication that was not given, which it never does here.
     */
    public function __invoke(AnswerReauthenticationRequest $request, AskedReauthentication $reauthenticationId): RefusalResponse|Refusal|null
    {
        $publicId = $reauthenticationId->reauthentication->public_id;
        $factor = $request->secondFactor();
        $outcome = $factor === null
            ? $this->reauthenticating->byPassword($request, $publicId, $request->answer())
            : $this->reauthenticating->bySecondFactor(
                $request,
                $publicId,
                $factor,
                $request->answer(),
                $factor === SecondFactorType::PasskeyOrSecurityKey ? KeptInBrowser::takeCeremony($request->session(), Reauthenticating::STEP) : null,
                $request->passwordInUse(),
            );
        if ($outcome->isGranted()) {
            return null;
        }
        $refusal = $outcome->result instanceof Refusal ? $outcome->result : throw new \LogicException('Giving a reauthentication answers it given or refused.');

        return $this->asSent($request, $reauthenticationId, $refusal, $outcome->waitSeconds);
    }

    /**
     * The refusal as this operation's input names its fields: a wrong password, code, recovery code or
     * passkey answer under `answer`, the password in use under its own name; and a wait, after wrong
     * passwords or after wrong second-factor answers, with its seconds.
     *
     * @param  AnswerReauthenticationRequest  $request  The request.
     * @param  AskedReauthentication  $asked  The reauthentication.
     * @param  Refusal  $refusal  The flow's refusal.
     * @param  int  $secondFactorWait  The seconds a wait after wrong second-factor answers still runs, as
     *                                 the flow carried them; nought for any other refusal.
     */
    private function asSent(AnswerReauthenticationRequest $request, AskedReauthentication $asked, Refusal $refusal, int $secondFactorWait): RefusalResponse|Refusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields[$field === Reauthenticating::PASSWORD_IN_USE_FIELD ? $field : 'answer'] = $words;
        }
        $named = new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields, $refusal->permission);
        if ($secondFactorWait > 0) {
            return new RefusalResponse($named, ['Retry-After' => (string) $secondFactorWait]);
        }
        $person = $refusal->code === RefusalCode::OverLimit && $this->heldPassword($request, $refusal) ? $this->accounts->ofReauthentication($asked->reauthentication) : null;
        if ($person === null) {
            return $named;
        }
        $countedAs = $this->security->countedAs($person);
        $seconds = $this->wrongPasswords->pastCeiling($request, $countedAs) ? 0 : $this->wrongPasswords->secondsLeft($request, $countedAs);

        return $seconds > 0 ? new RefusalResponse($named, ['Retry-After' => (string) $seconds]) : $named;
    }

    /**
     * Whether a refusal of a wait is about a password, the one typed as the way or the password in use,
     * as against a second factor's answers.
     *
     * @param  AnswerReauthenticationRequest  $request  The request.
     * @param  Refusal  $refusal  The refusal.
     */
    private function heldPassword(AnswerReauthenticationRequest $request, Refusal $refusal): bool
    {
        return $request->secondFactor() === null || isset($refusal->fields[Reauthenticating::PASSWORD_IN_USE_FIELD]);
    }
}
