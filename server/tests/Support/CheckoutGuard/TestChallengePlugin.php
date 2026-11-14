<?php

declare(strict_types=1);

namespace Tests\Support\CheckoutGuard;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A challenge plugin the checkout guard's tests install and turn on as an admin would (docs/design.md
 * SEC-15). The registry makes a plugin afresh for each hand-out, so it keeps nothing between an issue and
 * a verify: an answer passes when its response is {@see passingResponse()} of its challenge's id. A test
 * can make it refuse, as a service that cannot be reached does, and read the address it was last given.
 * Both are kept for the process and set back by the tests' base before each test.
 */
final class TestChallengePlugin implements ChallengeInterface
{
    /** Whether it refuses every issue and verify as unavailable. */
    public static bool $refusing = false;

    /** The caller's address it was last given, by an issue or a verify; null before any. */
    public static ?string $lastAddress = null;

    /**
     * The response that passes a challenge with this id.
     *
     * @param  string  $challengeId  The plugin's own id.
     */
    public static function passingResponse(string $challengeId): string
    {
        return 'pass:'.$challengeId;
    }

    /**
     * It is ready unless it refuses.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(! self::$refusing, self::$refusing ? 'The test challenge refuses.' : 'The test challenge is ready.');
    }

    /**
     * Issue a challenge with an id of its own, holding a full stop, which the guard must carry whole.
     *
     * @param  ChallengeRequest  $request  The form and the caller.
     */
    #[\Override]
    public function issue(ChallengeRequest $request): Challenge|Refusal
    {
        self::$lastAddress = $request->callerAddress;
        if (self::$refusing) {
            return new Refusal(RefusalCode::Unavailable, 'Not now.', 'The test challenge was told to refuse.');
        }

        return new Challenge('test.'.bin2hex(random_bytes(6)), ['form' => $request->formName, 'siteKey' => 'sampleSiteKey']);
    }

    /**
     * Pass an answer whose response is the passing one for its challenge.
     *
     * @param  ChallengeAnswer  $answer  The answer.
     */
    #[\Override]
    public function verify(ChallengeAnswer $answer): ChallengeVerdict|Refusal
    {
        self::$lastAddress = $answer->callerAddress;
        if (self::$refusing) {
            return new Refusal(RefusalCode::Unavailable, 'Not now.', 'The test challenge was told to refuse.');
        }

        return $answer->response === self::passingResponse($answer->challengeId) ? new ChallengeVerdict(true) : new ChallengeVerdict(false, 'The answer is wrong.');
    }
}
