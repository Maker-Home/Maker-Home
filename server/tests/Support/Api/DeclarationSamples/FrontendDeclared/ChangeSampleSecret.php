<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples\FrontendDeclared;

use Tests\Support\Api\DeclarationSamples\SampleSecretRequest;

/**
 * Change a sample secret: a first-party frontend's key beside the person's token.
 *
 * It exists only for the tests.
 */
final readonly class ChangeSampleSecret
{
    /**
     * Nothing to say.
     *
     * @param  SampleSecretRequest  $request  The secret.
     */
    public function __invoke(SampleSecretRequest $request): null
    {
        return null;
    }
}
