<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An operation that answers an array, which says nothing of its shape.
 */
final readonly class ReturnsArray
{
    /**
     * Something.
     *
     * @return array<string, string>
     */
    public function __invoke(): array
    {
        return [];
    }
}
