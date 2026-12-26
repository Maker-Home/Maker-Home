<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Support\Api\FailedResponse;
use App\Support\Refusal;
use Tests\Support\Api\People\SampleStatus;

/**
 * The failure sample: answers as its script says, after its input is checked, marking its answer as a
 * failure where the script says to.
 *
 * It exists only for the tests.
 */
final readonly class RespondAsScripted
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
        if ($this->script->mark) {
            FailedResponse::mark($request);
        }
        $answer = $this->script->result;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer ?? new SampleStatus(true);
    }
}
