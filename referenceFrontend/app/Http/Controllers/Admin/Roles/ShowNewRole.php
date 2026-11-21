<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleNeedChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/new`: the form that makes a role (docs/design.md PRM-3): its name, a level in each
 * area, the permissions that stand apart, offered from the catalogue, and the certifications in use it
 * may need (PRM-7).
 */
final readonly class ShowNewRole
{
    /**
     * @param  PermissionCatalogue  $catalogue  The permissions that stand apart.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  RoleNeedChoices  $needs  The certifications it may need.
     */
    public function __construct(
        private PermissionCatalogue $catalogue,
        private AdminAnswers $answers,
        private Factory $views,
        private RoleNeedChoices $needs,
    ) {}

    /**
     * The form.
     */
    public function __invoke(): Response
    {
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPermissions', 'New role');
        }

        return new Response($this->views->make('admin.roles.new', [
            'apart' => PermissionCatalogue::apart($permissions),
            'needChoices' => $this->needs->read(),
        ])->render());
    }
}
