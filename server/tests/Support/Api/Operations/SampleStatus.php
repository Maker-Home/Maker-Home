<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * A public answer with nothing personal in it.
 */
final readonly class SampleStatus
{
    /**
     * @param  bool  $up  Always true.
     */
    public function __construct(public bool $up) {}
}
