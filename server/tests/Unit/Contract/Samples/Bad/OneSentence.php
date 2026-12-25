<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An operation whose header is its summary alone.
 */
final readonly class OneSentence
{
    /**
     * Nothing, as an answer with no body.
     */
    public function __invoke(): null
    {
        return null;
    }
}
