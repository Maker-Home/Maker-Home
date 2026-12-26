<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples;

/**
 * An operation a limit is counted against by one of its fields, for the route walk's own test.
 *
 * It exists only for the tests.
 */
final readonly class AimTargets
{
    /**
     * Nothing.
     *
     * @param  AimTargetsRequest  $request  The input.
     */
    public function __invoke(AimTargetsRequest $request): null
    {
        return null;
    }
}
