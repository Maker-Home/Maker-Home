<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Support\Contract\Example;

/**
 * A public answer with nothing personal in it.
 */
#[Example(['up' => true])]
final readonly class SampleStatus
{
    /**
     * @param  bool  $up  Always true.
     */
    public function __construct(public bool $up) {}
}
