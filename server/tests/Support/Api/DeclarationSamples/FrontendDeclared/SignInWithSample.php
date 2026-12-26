<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples\FrontendDeclared;

use Tests\Support\Api\DeclarationSamples\SampleSecretRequest;
use Tests\Support\Api\People\SampleStatus;

/**
 * Sign in with a sample secret: a first-party frontend's key alone passes on what was typed.
 *
 * It exists only for the tests.
 */
final readonly class SignInWithSample
{
    /**
     * Always up.
     *
     * @param  SampleSecretRequest  $request  The secret.
     */
    public function __invoke(SampleSecretRequest $request): SampleStatus
    {
        return new SampleStatus(true);
    }
}
