<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples\FrontendDeclared;

use Tests\Support\Api\Operations\SampleStatus;

/**
 * Read a sample sign-in, with no input, for the route walk's own test.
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
