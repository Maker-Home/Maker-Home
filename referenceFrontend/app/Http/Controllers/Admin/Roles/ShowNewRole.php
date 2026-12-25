<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleNeedChoices;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Roles\RoleForm;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/new`: the form that makes a role (PRM-3): its name, its permissions in
 * the permissions component, with Advanced and the roles that hold each, and the certifications in use it
 * may need (PRM-7). The form carries an idempotency key, the one it last sent where that sending's outcome
 * is not known, so a second press makes one role (API-4).
 */
final readonly class ShowNewRole
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  PermissionCatalogue  $catalogue  The permissions, and the roles that hold each.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  RoleNeedChoices  $needs  The certifications it may need.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private CurrentPerson $access,
        private PermissionCatalogue $catalogue,
        private AdminResponses $responses,
        private Factory $views,
        private RoleNeedChoices $needs,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $this->catalogue->askAll();
        $this->catalogue->askRoles();
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', 'New role');
        }
        $roles = $this->catalogue->roles();
        if ($roles instanceof Refusal) {
            return $this->responses->refusedPage($roles, 'listRoles', 'New role');
        }

        return new Response($this->views->make('admin.roles.new', [
            'grid' => $grid,
            'chips' => RoleForm::chips($roles, null, $grid->keys()),
            'needChoices' => $this->needs->read(),
            'idempotencyKey' => $this->keys->forForm($request, CreateRole::FORM),
        ])->render());
    }
}
