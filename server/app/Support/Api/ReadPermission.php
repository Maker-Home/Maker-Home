<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Middleware\CheckScope;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Whether a caller holds the permission a record's read declares on its route (docs/design.md API-10, API-26),
 * read from that declaration and asked of the permission function as the read's own step asks it, so a record's
 * answer for the check of `If-Match` ({@see PathRecordAnswer}) gives nothing to a caller the read would refuse,
 * and follows the read wherever its declaration moves.
 */
final readonly class ReadPermission
{
    /**
     * @param  Router  $router  The application's routes, the read's among them.
     * @param  OperationDeclarations  $operations  Reads what the read declares.
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  CheckScope  $scopes  The step for scopes, whose one decision says whether a token reaches the read.
     */
    public function __construct(
        private Router $router,
        private OperationDeclarations $operations,
        private PermissionAnswer $permissions,
        private CheckScope $scopes,
    ) {}

    /**
     * Whether the caller holds the permission the read declares; true where the read is public.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  class-string  $readController  The read's controller, invoked whole.
     *
     * @throws \LogicException When no route is the read's: the record's answer names a read that is not there.
     */
    public function holds(Caller $caller, string $readController): bool
    {
        $permission = $this->permissionOf($readController);

        return $permission === null || ($this->reachedByToken($caller, $readController) && $this->permissions->forOperation($caller, $permission) === true);
    }

    /**
     * Whether the caller holds the permission the read declares for the one record it reads, as the read's
     * step for the operation and then its step for records ask it, over its every-record key and the mine
     * key it is open to beside it; true where the read is public. A mine key, which a relationship gives, such
     * as a person's own record or a household's payer, is reached through that record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  class-string  $readController  The read's controller, invoked whole.
     * @param  object  $record  The record its path names.
     *
     * @throws \LogicException When no route is the read's: the record's answer names a read that is not there.
     */
    public function holdsFor(Caller $caller, string $readController, object $record): bool
    {
        $permissions = $this->operations->read($this->routeOf($readController))->permissions();

        return $permissions === []
            || ($this->reachedByToken($caller, $readController) && $this->permissions->forOperation($caller, ...$permissions) === true && $this->permissions->forRecord($caller, $permissions, $record) === true);
    }

    /**
     * Whether the caller's token reaches the read, decided by the read's step for scopes itself
     * ({@see CheckScope::refusal()}), so the two cannot part: a token of another scope, such as a link's that
     * confirms an address, or a narrowed token whose choice does not include the read, is refused the read,
     * and so is given no version of the record; a caller with no token, and any token the read admits, is.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  class-string  $readController  The read's controller, invoked whole.
     */
    private function reachedByToken(Caller $caller, string $readController): bool
    {
        $route = $this->routeOf($readController);

        return $this->scopes->refusal($caller, $this->operations->read($route)->scopes, $route) === null;
    }

    /**
     * The permission the read declares; null where it is public.
     *
     * @param  class-string  $readController  The read's controller, invoked whole.
     *
     * @throws \LogicException When no route is the read's.
     */
    private function permissionOf(string $readController): ?Permission
    {
        return $this->operations->read($this->routeOf($readController))->permission;
    }

    /**
     * The read's route.
     *
     * @param  class-string  $readController  The read's controller, invoked whole.
     *
     * @throws \LogicException When no route is the read's.
     */
    private function routeOf(string $readController): Route
    {
        $route = $this->router->getRoutes()->getByAction($readController.'@__invoke');
        if ($route === null) {
            throw new \LogicException("No route reads with {$readController}.");
        }

        return $route;
    }
}
