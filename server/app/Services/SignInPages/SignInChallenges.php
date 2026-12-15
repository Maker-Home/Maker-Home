<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChallengeForm;
use App\Http\Resources\Challenges\Challenge;
use App\Services\Challenges\Challenges;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * The challenge a public step of signing in asks (docs/design.md SEC-15, SSO-13): issued and judged for the
 * form {@see ChallengeForm::SignIn} through the one way the core asks a challenge ({@see Challenges}), as a
 * checkout's is for its own form. While a challenge plugin is on, every step by which a caller who is
 * nobody sends a secret or asks for one demands a passing answer: the password, the request for an
 * emailed link, the new password from a link and the second factor's answer, on the server's own pages
 * and through a first-party frontend's operations alike. The flow that a page and an operation share asks
 * it, and refuses.
 *
 * A caller who is somebody, a person signed in or an integration key calling for itself, is never asked
 * (Caller::isSomebody()); a frontend's key, which states the address of the visitor it calls for, is, and
 * so is a browser on the server's own pages, which no API caller stands for. An answer that cannot be
 * judged refuses the step and is written as a security event of its own type, at most once a minute.
 */
final readonly class SignInChallenges
{
    /** What a person is told whose step was sent with no passing answer. */
    public const string NEEDED = 'Please complete the check that you are a person, then try again.';

    /** What a person is told while no answer can be judged. */
    public const string UNAVAILABLE = 'Signing in cannot be done here just now. Please try again later.';

    /**
     * @param  Challenges  $challenges  The challenge plugin.
     * @param  SecurityEvents  $events  Where an answer that could not be judged is written.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Challenges $challenges,
        private SecurityEvents $events,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a step of signing in asks this caller the challenge: while a challenge plugin is on, of a
     * caller who is nobody.
     *
     * @param  Request  $request  The request, with the caller's address.
     */
    public function asks(Request $request): bool
    {
        return ! Caller::find($request)?->isSomebody(AddressDetails::of($request)) && $this->challenges->canAsk();
    }

    /**
     * Issue a challenge for a step of signing in.
     *
     * @param  Request  $request  The request, with the caller's address.
     * @return Challenge|Refusal A refusal with code `unavailable` when no challenge plugin can be had, or
     *                           its own when it cannot issue one now.
     */
    public function issue(Request $request): Challenge|Refusal
    {
        return $this->challenges->issue(ChallengeForm::SignIn, AddressDetails::of($request)->callerAddress());
    }

    /**
     * Judge the answer a step was sent with, where the step asks one.
     *
     * @param  Request  $request  The request, with the caller's address.
     * @param  ?string  $answer  The answer as sent: the challenge's id, a full stop and the response; null for none.
     * @return ?Refusal Null where the step asks none or the answer passed. A refusal with code
     *                  `challengeNeeded`, naming the field `challengeAnswer`, for no answer or one that did
     *                  not pass; `unavailable` where it cannot be judged now.
     */
    public function check(Request $request, #[\SensitiveParameter] ?string $answer): ?Refusal
    {
        if (! $this->asks($request)) {
            return null;
        }
        if ($answer === null || trim($answer) === '') {
            return self::needed('No answer to the challenge was sent: a step of signing in asks one of a caller who is nobody while a challenge plugin is on.');
        }
        $passed = $this->challenges->passes(ChallengeForm::SignIn, $answer, AddressDetails::of($request)->callerAddress());
        if ($passed instanceof Refusal) {
            $this->log->warning('A sign-in step\'s challenge could not be judged', ['code' => $passed->code->value]);
            try {
                $this->events->challengeNotChecked(ChallengeForm::SignIn);
            } catch (\Throwable $failure) {
                $this->log->warning('A challenge that could not be checked could not be written as a security event', ['exception' => $failure]);
            }

            return new Refusal(RefusalCode::Unavailable, self::UNAVAILABLE, 'A step of signing in asks a challenge, and the challenge plugin cannot judge an answer now.');
        }

        return $passed ? null : self::needed('The answer to the challenge did not pass: draw a new challenge, and send its answer.');
    }

    /**
     * The refusal of a step sent with no passing answer.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function needed(string $why): Refusal
    {
        return new Refusal(RefusalCode::ChallengeNeeded, self::NEEDED, $why, ['challengeAnswer' => self::NEEDED]);
    }
}
