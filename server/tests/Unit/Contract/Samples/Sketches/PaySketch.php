<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

/**
 * Pay for a sketch. Refused without an idempotency key.
 */
final readonly class PaySketch
{
    /**
     * Nothing to say.
     *
     * @param  string  $sketchId  The sketch.
     */
    public function __invoke(string $sketchId): null
    {
        return null;
    }
}
