<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * What type of place a PHP file is, which decides the rules that depend on where code lives.
 */
enum PathType: string
{
    /** `config/*.php`: the one place the environment is read. */
    case Configuration = 'configuration';

    /** An entry point or the bootstrap: may read the process environment directly. */
    case EntryPoint = 'entryPoint';

    /** Routes, migrations, service providers, views and tests: facades and helpers are allowed. */
    case Wiring = 'wiring';

    /** `app/Services/`: the one place a model's static query methods are called. */
    case Services = 'services';

    /** Every other session: collaborators by constructor only. */
    case Code = 'code';

    /**
     * Whether Laravel's facades and helper functions may be used here.
     */
    public function allowsFacades(): bool
    {
        return $this === self::Configuration || $this === self::EntryPoint || $this === self::Wiring;
    }
}
