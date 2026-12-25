<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An operation whose input has a rule with no translation.
 *
 * Its description, which every operation carries.
 */
final readonly class TakesUuid
{
    /**
     * Nothing.
     *
     * @param  UuidRequest  $request  The input.
     */
    public function __invoke(UuidRequest $request): null
    {
        return null;
    }
}
