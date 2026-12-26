<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Support\Refusal;
use Tests\Support\Api\People\SampleStatus;

/**
 * The aimed failure sample: answers as its script says, after its input, an account it is aimed at, is
 * checked.
 *
 * It exists only for the tests.
 */
final readonly class RespondAimed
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
        $answer = $this->script->result;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer ?? new SampleStatus(true);
    }
}
