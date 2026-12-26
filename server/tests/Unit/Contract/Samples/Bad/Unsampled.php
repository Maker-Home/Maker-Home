<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An answer with no example, one of whose fields says nothing of what it holds.
 */
final readonly class Unsampled
{
    /**
     * @param  string  $title  What it is called.
     */
    public function __construct(public string $title, public string $note) {}
}
