<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An operation whose answer is not a resource class.
 *
 * Its description, which every operation carries.
 */
final readonly class ReturnsMutable
{
    /**
     * Something.
     */
    public function __invoke(): MutableResource
    {
        return new MutableResource('name');
    }
}
