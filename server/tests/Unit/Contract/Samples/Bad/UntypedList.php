<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An answer with a list whose items nothing declares.
 */
final readonly class UntypedList
{
    /**
     * @param  array<mixed>  $things  Things of some type.
     */
    public function __construct(public array $things) {}
}
