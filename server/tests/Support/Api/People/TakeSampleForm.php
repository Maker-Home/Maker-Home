<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * Take a sample one-click answer: a form body, and the link's secret in the query.
 *
 * It exists only for the tests.
 */
final readonly class TakeSampleForm
{
    /**
     * What it read.
     *
     * @param  SampleFormRequest  $request  The form and the secret.
     */
    public function __invoke(SampleFormRequest $request): SampleFormTaken
    {
        return new SampleFormTaken($request->secret(), $request->answer());
    }
}
