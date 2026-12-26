<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\People;

use Tests\Unit\Contract\Samples\Bad\Unsampled;
use Tests\Unit\Contract\Samples\Bad\UnsampledRequest;

/**
 * Make a sample that the contract cannot show: its body and its answer carry no example.
 *
 * It exists only for the tests.
 */
final readonly class MakeUnsampled
{
    /**
     * The sample made.
     *
     * @param  UnsampledRequest  $request  What it is called.
     */
    public function __invoke(UnsampledRequest $request): Unsampled
    {
        return new Unsampled('', '');
    }
}
