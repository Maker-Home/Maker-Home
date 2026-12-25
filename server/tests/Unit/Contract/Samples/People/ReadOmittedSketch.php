<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\People;

use Tests\Unit\Contract\Samples\Bad\Omitted;

/**
 * An operation whose answer the client cannot carry.
 *
 * Its description, which every operation carries.
 */
final readonly class ReadOmittedSketch
{
    /**
     * Something.
     */
    public function __invoke(): Omitted
    {
        return new Omitted('');
    }
}
