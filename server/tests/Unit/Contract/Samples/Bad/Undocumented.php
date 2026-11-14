<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

final readonly class Undocumented
{
    /**
     * Nothing, as an answer with no body.
     */
    public function __invoke(): null
    {
        return null;
    }
}
