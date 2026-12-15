<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\ApiClient;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\OrganizationTime;
use App\Services\Checkout\ChallengePages;
use App\Support\SignIn\SignInCheck;
use Illuminate\Http\Request;

/**
 * The check the frontend's sign-in forms draw (docs/design.md SEC-15): the sign-in form, wherever it is
 * drawn, the page that asks for a sign-in link, the reset page, the page that sets a new password and the
 * second factor's step. While the organization's answer says a check is asked of the visitor, the form
 * reads a challenge for the form `signIn` (`readSignInChallenge`) and draws it ({@see ChallengePages}), and
 * its button waits for it; otherwise nothing is read. A page draws one check for all its sign-in forms: it
 * is read once a request.
 */
final readonly class SignInChallenges
{
    /** The request attribute the check is kept under for the one request. */
    private const string ATTRIBUTE = 'mh.signInCheck';

    /**
     * @param  ApiClient  $api  The API, for the challenge.
     * @param  OrganizationTime  $organization  Whether the check is asked.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $organization,
    ) {}

    /**
     * The check this request's sign-in forms draw.
     *
     * @param  Request  $request  The page's request.
     */
    public function forPage(Request $request): SignInCheck
    {
        $kept = $request->attributes->get(self::ATTRIBUTE);
        if ($kept instanceof SignInCheck) {
            return $kept;
        }
        $check = new SignInCheck(false, null);
        if (ChallengePages::asked($this->organization->organization())) {
            try {
                $check = new SignInCheck(true, ChallengePages::shown($request, $this->api->readSignInChallenge()));
            } catch (UnexpectedAnswer) {
                $check = new SignInCheck(true, null);
            }
        }
        $request->attributes->set(self::ATTRIBUTE, $check);

        return $check;
    }
}
