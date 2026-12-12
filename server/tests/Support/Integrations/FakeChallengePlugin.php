<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\Capabilities\PluginDetail;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\SelfTestResult;

/**
 * A working challenge plugin in memory (docs/design.md INT-5, SEC-15): a challenge it issued passes
 * once, answered with {@see passingResponse()}, and anything else fails.
 */
final class FakeChallengePlugin implements ChallengeInterface, PluginStatus
{
    /** @var array<string, bool> The challenges it issued, by id, and whether each is still open. */
    private array $open = [];

    /**
     * The answer that passes a challenge.
     *
     * @param  Challenge  $challenge  The challenge.
     */
    public static function passingResponse(Challenge $challenge): string
    {
        return 'pass:'.$challenge->challengeId;
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, 'The fake challenge is ready.');
    }

    /**
     * Issue a challenge.
     *
     * @param  ChallengeRequest  $request  The form and the caller.
     */
    #[\Override]
    public function issue(ChallengeRequest $request): Challenge
    {
        $id = 'challenge-'.(count($this->open) + 1);
        $this->open[$id] = true;

        return new Challenge($id, ['form' => $request->formName]);
    }

    /**
     * Pass an answer to an open challenge that is its passing response, once.
     *
     * @param  ChallengeAnswer  $answer  The answer.
     */
    #[\Override]
    public function verify(ChallengeAnswer $answer): ChallengeVerdict
    {
        if (! ($this->open[$answer->challengeId] ?? false)) {
            return new ChallengeVerdict(false, 'No such challenge is open.');
        }
        $this->open[$answer->challengeId] = false;

        return $answer->response === 'pass:'.$answer->challengeId ? new ChallengeVerdict(true) : new ChallengeVerdict(false, 'The answer is wrong.');
    }

    /**
     * It gives one line of detail of itself, as a plugin that declares it may.
     *
     * @return list<PluginDetail>
     */
    #[\Override]
    public function details(): array
    {
        return [new PluginDetail('Type', 'A fake challenge in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
