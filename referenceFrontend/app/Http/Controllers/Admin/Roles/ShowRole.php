<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleNeedChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/{roleId}`: one role, in the form that changes it, with who holds it a page at a time
 * (docs/design.md PRM-3, PRM-8), and the way to retire it. Who holds it is also what the dialog that sends
 * a change shows, so the person sees whose powers the change reaches before it is saved. An answer the
 * page cannot read is shown as the refusal `unexpected`, never as an error page: a role with a level the
 * client does not know among them, since the form, which always sends every area's level, would save it
 * as none. The form and retiring are offered to a holder of the global admin permission alone, which
 * changing and retiring ask (PRM-7); anyone else reads the role's levels. It says which certifications the
 * role needs, and the form offers those in use (PRM-7); for anyone else the disabled form ticks what it
 * needs and reads no certification.
 */
final readonly class ShowRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The permissions that stand apart.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  What the signed-in person may do, which offers the changes.
     * @param  RoleNeedChoices  $needs  The certifications the form offers the role as what it needs.
     */
    public function __construct(
        private ApiClient $api,
        private PermissionCatalogue $catalogue,
        private AdminAnswers $answers,
        private Factory $views,
        private CurrentPerson $person,
        private RoleNeedChoices $needs,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the holders' cursor in its query.
     * @param  string  $roleId  The role's id.
     */
    public function __invoke(Request $request, string $roleId): Response
    {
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
            $holders = $this->api->listGivenRoles($roleId, cursor: FormInput::query($request, 'cursor'));
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableAnswer::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->answers->refusedPage($holders, 'listGivenRoles', $role->name);
        }

        return new Response($this->views->make('admin.roles.show', [
            'role' => $role,
            'apart' => PermissionCatalogue::apart($permissions),
            'holders' => $holders,
            'needChoices' => $this->person->holds(PermissionKey::SystemGlobalAdmin) ? $this->needs->read($role->needsCertifications) : RoleNeeds::choices(null, $role->needsCertifications),
            'mayChange' => $this->person->holds(PermissionKey::SystemGlobalAdmin),
        ])->render());
    }
}
