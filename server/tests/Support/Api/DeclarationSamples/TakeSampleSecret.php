<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples;

/**
 * Take a sample secret, from a folder that is not first-party, for the route walk's own test.
 *
 * It exists only for the tests.
 */
final readonly class TakeSampleSecret
{
    /**
     * Nothing.
     *
     * @param  SampleSecretRequest  $request  The secret.
     */
    public function __invoke(SampleSecretRequest $request): null
    {
        return null;
    }
}
