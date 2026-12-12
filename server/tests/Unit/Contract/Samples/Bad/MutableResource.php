<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An answer that is not a readonly class.
 */
final class MutableResource
{
    /**
     * @param  string  $name  A name.
     */
    public function __construct(public string $name) {}
}
