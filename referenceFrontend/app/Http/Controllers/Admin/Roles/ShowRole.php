<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\NeededCertification;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleNeedChoices;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Admin\Roles\UnreadableResponse;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/{roleId}`: one role's page, which is its form, open to a person who may change roles and
 * read only for anyone else (PRM-3, PRM-7, PRM-8, ADM-1, `reference/architecture.md`).
 *
 * The fields and Save are open only where the caller may call changeRole; for anyone else they are drawn
 * disabled with the kit's words, and the page reads no certification. A change is drawn as a review before it
 * is saved. Opened from the list of roles, the page steps through it; opened from another page of the admin
 * screens, Back alone leads there; opened any other way, Back leads to the list. An answer the page cannot
 * read is shown as the refusal `unexpected`, never as an error page.
 */
final readonly class ShowRole
{
    /** How many of the role's holders the card shows before See all. */
    public const int HOLDERS = 10;

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'roleForm';

    /** The part that holds the head. */
    public const string HEAD = 'roleHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'roleFields';

    /** The parts Discard redraws: the head and the form, drawn again from the role as it stands. */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PermissionCatalogue  $catalogue  The permissions, and the other roles that hold each.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  What the signed-in person may do, which opens the fields.
     * @param  RoleNeedChoices  $needs  The certifications the form offers the role as what it needs.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private PermissionCatalogue $catalogue,
        private AdminResponses $responses,
        private Factory $views,
        private CurrentPerson $person,
        private RoleNeedChoices $needs,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $roleId  The role's id.
     */
    public function __invoke(Request $request, string $roleId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->person->token();
        $role = $this->pool->readRole($roleId)->answer();
        if ($role instanceof Refusal) {
            return $this->responses->refusedPage($role, 'readRole', 'Role');
        }
        $this->catalogue->askAll();
        $this->catalogue->askRoles();
        $askedHolders = $this->pool->listRoleGrants($roleId, limit: self::HOLDERS, returnTotalSize: true);
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', $role->name);
        }
        $roles = $this->catalogue->roles();
        if ($roles instanceof Refusal) {
            return $this->responses->refusedPage($roles, 'listRoles', $role->name);
        }
        try {
            $holders = $askedHolders->answer();
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableResponse::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->responses->refusedPage($holders, 'listRoleGrants', $role->name);
        }
        $mayChange = $this->person->mayCall('changeRole');

        return new Response($this->views->make('admin.roles.show', [
            'role' => $role,
            'grid' => $grid,
            'chips' => RoleForm::chips($roles, $role->id, $grid->keys()),
            'needChoices' => $mayChange ? $this->needs->read($role->needsCertifications) : RoleNeeds::choices(null, $role->needsCertifications),
            'needsWere' => array_map(static fn (NeededCertification $one): string => $one->certificationId, $role->needsCertifications),
            'fieldsOpen' => $mayChange,
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'etag' => RecordTags::forForm($request, ChangeRole::FORM, $role->etag),
            'holders' => $holders,
            'steps' => $this->stepping->steps($request, RoleList::ROUTE, RoleList::OPERATION, $roleId, 'admin.roles.show', 'roleId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(RoleList::ROUTE), ListRoles::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
