<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Tools;

use App\Enums\Catalogue\Permission;

/**
 * A sample operation whose own code names two permissions: one by its case and one written as a key, for the
 * check that a controller names only what its route declares.
 *
 * It exists only for the tests.
 */
final readonly class ReadToolHours
{
    /**
     * The permissions it would ask in its own code.
     *
     * @return list<string>
     */
    public function __invoke(): array
    {
        return [Permission::AccessToolEdit->value, 'access.area.view'];
    }
}
