<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Support\Refusal;
use Tests\Support\Api\Operations\SampleStatus;

/**
 * The failure sample: answers as its script says, after its input is checked.
 */
final readonly class AnswerAsScripted
{
    /**
     * @param  FailureScript  $script  What to answer.
     */
    public function __construct(private FailureScript $script) {}

    /**
     * Answer.
     *
     * @param  FailureSampleRequest  $request  The input, checked.
     *
     * @throws \Throwable What the script says to throw.
     */
    public function __invoke(FailureSampleRequest $request): SampleStatus|Refusal
    {
        $this->script->runs++;
        if ($this->script->first !== null) {
            ($this->script->first)();
        }
        $answer = $this->script->answer;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer ?? new SampleStatus(true);
    }
}
