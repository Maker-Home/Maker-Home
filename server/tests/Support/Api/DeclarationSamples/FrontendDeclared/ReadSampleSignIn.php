<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples\FrontendDeclared;

use Tests\Support\Api\People\SampleStatus;

/**
 * Read a sample sign-in, with no input, for the route walk's own test.
 *
 * It exists only for the tests.
 */
final readonly class ReadSampleSignIn
{
    /**
     * Always up.
     */
    public function __invoke(): SampleStatus
    {
        return new SampleStatus(true);
    }
}
