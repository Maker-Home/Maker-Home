<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendReauthentication;

use App\Http\Resources\FrontendReauthentication\AnsweredReauthentication;
use App\Services\SignInPages\Reauthenticating;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Give a reauthentication by pressing the emailed link this browser opened (docs/design.md SEC-59, SEC-20,
 * R96): the link is used up and the reauthentication given, in one transaction the flow opens, and the browser's
 * session is given a new handle, which the answer carries. A second press within seconds is answered as
 * the first and gives nothing again.
 *
 * A link not opened in this browser, used, run out or whose reauthentication no longer waits is `linkNotWorking`;
 * a reauthentication waiting on a sign-in session this browser is not signed in to is `signInNeeded`; a person who
 * has a second factor is `secondFactorNeeded`, since a link never proves them. Every rule of it is
 * {@see Reauthenticating}'s.
 */
final readonly class AnswerReauthenticationByLink
{
    /**
     * @param  Reauthenticating  $reauthenticating  Gives the reauthentication with the link.
     */
    public function __construct(private Reauthenticating $reauthenticating) {}

    /**
     * Press it.
     *
     * @param  Request  $request  The call, with the browser's session.
     * @return AnsweredReauthentication|Refusal A refusal with code `linkNotWorking`, `signInNeeded` or `secondFactorNeeded`.
     *
     * @throws \LogicException When the flow answers a reauthentication that was not given, which it never does here.
     */
    public function __invoke(Request $request): AnsweredReauthentication|Refusal
    {
        $given = $this->reauthenticating->byLink($request);
        $reauthentication = $given->result;
        if ($reauthentication instanceof Refusal) {
            return $reauthentication;
        }
        if (! $given->isGranted()) {
            throw new \LogicException('Pressing a reauthentication\'s link answers it given or refused.');
        }

        return new AnsweredReauthentication($reauthentication->publicId());
    }
}
