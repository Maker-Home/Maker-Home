<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An operation whose answer has a list nothing declares the items of.
 *
 * Its description, which every operation carries.
 */
final readonly class ReturnsUntypedList
{
    /**
     * Something.
     */
    public function __invoke(): UntypedList
    {
        return new UntypedList([]);
    }
}
