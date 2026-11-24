<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Contract\ContractError;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Routing\Router;

/**
 * The entries of `x-catalogues.permissions` (docs/design.md PRM-1, API-10), worked out from what the
 * router's operations declare once and kept for the process, so a read of the catalogue does not work the
 * whole of it out again at every call. The routes do not change while a process runs.
 */
#[Singleton]
final class PermissionEntries
{
    /** @var ?array<string, array<string, mixed>> Each permission's entry, by its key, once worked out. */
    private ?array $entries = null;

    /**
     * @param  PermissionCatalogue  $catalogue  Works out the catalogue from what the operations declare.
     * @param  ContractGenerator  $generator  Reads what each operation declares.
     * @param  Router  $router  The routes.
     */
    public function __construct(
        private readonly PermissionCatalogue $catalogue,
        private readonly ContractGenerator $generator,
        private readonly Router $router,
    ) {}

    /**
     * Each permission's entry, by its key, in the catalogue's order.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws ContractError When the declarations and the facts break a rule, naming each.
     * @throws \LogicException When a route does not declare itself whole.
     */
    public function all(): array
    {
        return $this->entries ??= $this->catalogue->catalogues($this->generator->operationsOf($this->router->getRoutes()->getRoutes()))['permissions'];
    }
}
