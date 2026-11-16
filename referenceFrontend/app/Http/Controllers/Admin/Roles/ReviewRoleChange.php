<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Area;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\UnreadableAnswer;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/roles/{roleId}/review`: the step a change of a role is sent to before it is saved
 * (docs/design.md PRM-7, W-88 step 4): the role as it is stored beside the change the form sends, area by
 * area, the name, and each permission that stands apart added or taken away, and who the change reaches,
 * the first page of the role's holders whatever page the role's own page was on, saying when more hold it.
 * Its one form sends the change as it was typed to `changeRole` (ChangeRole), which asks for the
 * reauthentication. Nothing is saved here. A form that does not hold a level for each area goes back to the role's
 * page with the fault marked, and an answer the page cannot read is shown as the refusal `unexpected`.
 */
final readonly class ReviewRoleChange
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The meaning of each permission that stands apart.
     * @param  AdminAnswers  $answers  The page when the API refuses, and back to the form.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PermissionCatalogue $catalogue,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The step.
     *
     * @param  Request  $request  The role form, as typed.
     * @param  string  $roleId  The role's id.
     */
    public function __invoke(Request $request, string $roleId): Response|RedirectResponse
    {
        $sent = RoleForm::levels($request);
        if ($sent instanceof ShownRefusal) {
            return $this->answers->back($sent, $request);
        }
        $role = $this->api->readRole($roleId);
        if ($role instanceof Refusal) {
            return $this->answers->refusedPage($role, 'readRole', 'Role');
        }
        $unknown = RoleForm::unknownLevel($role->levels);
        if ($unknown !== null) {
            return $this->answers->refusedPage(UnreadableAnswer::of($unknown), 'readRole', $role->name);
        }
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPermissions', $role->name);
        }
        try {
            $holders = $this->api->listGivenRoles($roleId);
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableAnswer::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->answers->refusedPage($holders, 'listGivenRoles', $role->name);
        }

        $after = $sent->toArray();
        $levels = [];
        foreach (Area::cases() as $area) {
            $level = $after[$area->value] ?? null;
            $levels[$area->value] = ['now' => RoleForm::levelIn($role->levels, $area), 'after' => is_string($level) ? $level : ''];
        }
        $apartSent = array_values(array_unique(FormInput::values($request, RoleForm::APART)));
        $meanings = [];
        foreach (PermissionCatalogue::apart($permissions) as $permission) {
            $meanings[$permission->key] = $permission->meaning;
        }

        return new Response($this->views->make('admin.roles.review', [
            'role' => $role,
            'name' => FormInput::text($request, 'name'),
            'levels' => $levels,
            'apartSent' => $apartSent,
            'added' => array_values(array_diff($apartSent, $role->permissionsApart)),
            'takenAway' => array_values(array_diff($role->permissionsApart, $apartSent)),
            'meanings' => $meanings,
            'holders' => $holders,
        ])->render());
    }
}
