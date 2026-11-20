<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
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
     */
    public function __construct(
        private Router $router,
        private OperationDeclarations $operations,
        private PermissionAnswer $permissions,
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

        return $permission === null || $this->permissions->forOperation($caller, $permission) === true;
    }

    /**
     * Whether the caller holds the permission the read declares for the one record it reads, as the read's
     * step for the operation and then its step for records ask it; true where the read is public. A
     * permission a relationship gives, such as a person's own record, is reached through that record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  class-string  $readController  The read's controller, invoked whole.
     * @param  object  $record  The record its path names.
     *
     * @throws \LogicException When no route is the read's: the record's answer names a read that is not there.
     */
    public function holdsFor(Caller $caller, string $readController, object $record): bool
    {
        $permission = $this->permissionOf($readController);

        return $permission === null
            || ($this->permissions->forOperation($caller, $permission) === true && $this->permissions->forRecord($caller, $permission, $record) === true);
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
        $route = $this->router->getRoutes()->getByAction($readController.'@__invoke');
        if ($route === null) {
            throw new \LogicException("No route reads with {$readController}.");
        }

        return $this->operations->read($route)->permission;
    }
}
