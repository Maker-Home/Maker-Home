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
 * `GET /admin/roles/{roleId}`: one role, read-only, with the first of who holds it and their total, and
 * See all, which leads to Who has which role kept to the role (docs/design.md PRM-3, PRM-8, ADM-1), and in
 * its head Edit and the way to retire it. Who holds it is also what the step that reviews a change
 * shows, so the person sees whose powers the change reaches before it is saved. An answer the page cannot
 * read is shown as the refusal `unexpected`, never as an error page. The page shows what the role's form
 * holds, in its order: its name, its permissions in the permissions component, read-only, with Advanced
 * and, at the right of each opened permission, the other roles that hold it, and the certifications it
 * needs. Edit and retiring are offered to a holder of the global admin permission alone, which changing and
 * retiring ask (PRM-7), and drawn disabled for anyone else.
 *
 * `GET /admin/roles/{roleId}/edit` ({@see edit()}) is the form that changes it, a page of its own, since
 * its save is a step of a flow: it leads to the review of the change ({@see ReviewRoleChange}). The form
 * offers the certifications in use (PRM-7); for a person who may not change roles it is drawn disabled,
 * ticks what the role needs and reads no certification.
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
        ])->render());
    }

    /**
     * The page that changes the role: its one form, whose save is a step of a flow (the review of the
     * change), so it is a page of its own and never a modal.
     *
     * @param  string  $roleId  The role's id.
     */
    public function edit(string $roleId): Response
    {
        $role = $this->api->readRole($roleId);
        if ($role instanceof Refusal) {
            return $this->answers->refusedPage($role, 'readRole', 'Edit the role');
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->answers->refusedPage($grid, 'listPermissions', 'Edit '.$role->name);
        }
        $roles = $this->catalogue->roles();
        if ($roles instanceof Refusal) {
            return $this->answers->refusedPage($roles, 'listRoles', 'Edit '.$role->name);
        }

        return new Response($this->views->make('admin.roles.edit', [
            'role' => $role,
            'grid' => $grid,
            'chips' => RoleForm::chips($roles, $role->id, $grid->keys()),
            'needChoices' => $this->person->mayCall('changeRole') ? $this->needs->read($role->needsCertifications) : RoleNeeds::choices(null, $role->needsCertifications),
            'mayChange' => $this->person->mayCall('changeRole'),
        ])->render());
    }
}
