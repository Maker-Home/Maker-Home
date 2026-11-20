<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Areas` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Areas
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'changeArea',
        'createArea',
        'retireArea',
        'returnAreaToService',
        'setAreaRequirements',
        'takeAreaOutOfService',
    ];
}
