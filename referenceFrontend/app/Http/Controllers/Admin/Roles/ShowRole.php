<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleNeedChoices;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/{roleId}`: one role, in the form that changes it, with the first of who holds it and
 * their total, and See all, which leads to Who has which role kept to the role (docs/design.md PRM-3, PRM-8,
 * ADM-1), and the way to retire it. Who holds it is also what the dialog that sends
 * a change shows, so the person sees whose powers the change reaches before it is saved. An answer the
 * page cannot read is shown as the refusal `unexpected`, never as an error page. The form draws the role's
 * permissions with the permissions component, with Advanced and, at the right of each opened permission,
 * the other roles that hold it. The form and retiring are offered to a holder of the global admin
 * permission alone, which changing and retiring ask (PRM-7); anyone else reads the role's permissions in
 * the disabled form. It says which certifications the
 * role needs, and the form offers those in use (PRM-7); for anyone else the disabled form ticks what it
 * needs and reads no certification.
 */
final readonly class ShowRole
{
    /** How many of the role's holders the card shows before See all. */
    public const int HOLDERS = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The permissions, and the other roles that hold each.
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
     * @param  Request  $request  The request.
     * @param  string  $roleId  The role's id.
     */
    public function __invoke(Request $request, string $roleId): Response
    {
        $role = $this->api->readRole($roleId);
        if ($role instanceof Refusal) {
            return $this->answers->refusedPage($role, 'readRole', 'Role');
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->answers->refusedPage($grid, 'listPermissions', $role->name);
        }
        $roles = $this->catalogue->roles();
        if ($roles instanceof Refusal) {
            return $this->answers->refusedPage($roles, 'listRoles', $role->name);
        }
        try {
            $holders = $this->api->listGivenRoles($roleId, limit: self::HOLDERS, returnTotalSize: true);
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableAnswer::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->answers->refusedPage($holders, 'listGivenRoles', $role->name);
        }

        return new Response($this->views->make('admin.roles.show', [
            'role' => $role,
            'grid' => $grid,
            'chips' => RoleForm::chips($roles, $role->id, $grid->keys()),
            'holders' => $holders,
            'needChoices' => $this->person->mayCall('changeRole') ? $this->needs->read($role->needsCertifications) : RoleNeeds::choices(null, $role->needsCertifications),
            'mayChange' => $this->person->mayCall('changeRole'),
        ])->render());
    }
}
