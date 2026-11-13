<?php

declare(strict_types=1);

namespace Tests\Support\Stage;

/**
 * The parent of the sample fixture: a method it inherits is not the fixture's own, and is not callable.
 */
abstract class SampleFixtureBase
{
    /**
     * Inherited, so not callable from the stage.
     */
    public function inherited(): string
    {
        return 'inherited';
    }
}
