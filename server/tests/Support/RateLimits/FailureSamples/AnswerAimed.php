<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Support\Refusal;
use Tests\Support\Api\Operations\SampleStatus;

/**
 * The aimed failure sample: answers as its script says, after its input, an account it is aimed at, is
 * checked.
 */
final readonly class AnswerAimed
{
    /**
     * @param  FailureScript  $script  What to answer.
     */
    public function __construct(private FailureScript $script) {}

    /**
     * Answer.
     *
     * @param  AimedFailureSampleRequest  $request  The input, checked.
     *
     * @throws \Throwable What the script says to throw.
     */
    public function __invoke(AimedFailureSampleRequest $request): SampleStatus|Refusal
    {
        $this->script->runs++;
        $answer = $this->script->answer;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer ?? new SampleStatus(true);
    }
}
