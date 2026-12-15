<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Challenges\Challenge;
use App\Services\SignInPages\SignInChallenges;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a challenge for a step of signing in on a first-party frontend (docs/design.md SEC-15, API-13):
 * what the page draws its check with, issued for the form `signIn` and the visitor's address. A page reads
 * it only while the organization's `challengeRequired` says a check is asked, and sends its answer with the
 * step: a password, a request for an emailed link, a new password from a link, or the second factor's
 * answer. Nothing is kept and nobody is signed in; each read issues a new challenge. A caller who is
 * asked no check, the frontend's key calling for itself with no visitor's address stated, is refused, as
 * is any caller while no challenge plugin is on.
 */
final readonly class ReadSignInChallenge
{
    /**
     * @param  SignInChallenges  $challenges  The challenge of signing in.
     */
    public function __construct(private SignInChallenges $challenges) {}

    /**
     * Issue one.
     *
     * @param  Request  $request  The call, with the visitor's address.
     * @return Challenge|Refusal A refusal with code `unavailable` while no challenge plugin is on, for a
     *                           caller who is asked no check, or where the plugin cannot issue one now.
     */
    public function __invoke(Request $request): Challenge|Refusal
    {
        if (! $this->challenges->asks($request)) {
            return new Refusal(RefusalCode::Unavailable, 'No check is asked here.', 'A sign-in\'s challenge is issued only to a caller it is asked of: a visitor whose address the frontend states, while a challenge plugin is on.');
        }

        return $this->challenges->issue($request);
    }
}
