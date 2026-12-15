<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonPermission;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleLimitChoices;
use App\Support\Admin\Roles\HoldingLimitWords;
use App\Support\Admin\Roles\LimitChoices;
use App\Support\Admin\Roles\PowerWords;
use App\Support\Admin\Roles\UnreadableResponse;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}`: the roles one person holds, with what each is limited to, its end
 * and the way to change it ({@see ShowChangeRoleGrant}, in a modal) or end it; what the person may do and which role gives each; and the way to give them a role,
 * whose form is a page of its own ({@see ShowGiveRole}) shown in a modal (docs/design.md PRM-4, PRM-6,
 * PRM-5, PRM-7, PRM-8). A holding's limit is named from the areas, programs or mailing lists the page reads,
 * each only where a holding is limited to one of its type ({@see RoleLimitChoices::readForGrants()}). The roles held now are the person's own record's, which carries them whole; what they
 * may do is drawn whole in the permissions component, read only, filled where all under a cell or tick is
 * held and half filled where some is, with no Advanced, and at the right of each opened permission where
 * it comes from: "From Treasurer", a certification with until when and where it gives it, "Member" where
 * good standing gives it, and "In the Wood shop" where only a limited holding gives it. An answer
 * the page cannot read is shown as the refusal `unexpected`, never as an error page. Giving, changing
 * and ending a role are offered to a holder of the global admin permission alone, which each asks (PRM-7).
 */
final readonly class ShowPersonRoles
{
    /**
     * The parts that giving a role, changing a holding and ending it redraw in place
     * (public/assets/parts.js): the roles held, then what they let the person do.
     */
    public const string HELD = 'rolesHeld mayList';

    /**
     * The name of the form of a role's End it, by the given role, whose refusal its line draws.
     *
     * @param  string  $roleGrantId  The given role's id.
     */
    public static function endForm(string $roleGrantId): string
    {
        return 'endRole-'.$roleGrantId;
    }

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  PermissionCatalogue  $catalogue  What the person holds, and the grid it is drawn in.
     * @param  RoleLimitChoices  $limits  The records the holdings are limited to, by which each is named.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
        private PermissionCatalogue $catalogue,
        private RoleLimitChoices $limits,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with each list's cursor in its query.
     * @param  string  $personId  The person's id.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        try {
            $person = $this->pool->readPerson($personId)->answer();
        } catch (UnexpectedAnswer $failure) {
            $person = UnreadableResponse::of($failure);
        }
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', 'A person\'s roles');
        }
        // Once the person is given: what they hold and the catalogue, together.
        $this->catalogue->askGranted($personId);
        $this->catalogue->askAll();
        $permissions = $this->catalogue->listGranted($personId);
        if ($permissions instanceof Refusal) {
            return $this->responses->refusedPage($permissions, 'listPersonPermissions', 'A person\'s roles');
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', 'A person\'s roles');
        }

        $held = $person->roles ?? [];
        $limits = $this->limits->readForGrants($held);
        $sources = [];
        foreach ($permissions as $permission) {
            $sources[$permission->permission] = self::source($permission, $limits);
        }

        return new Response($this->views->make('admin.roles.person', [
            'personId' => $personId,
            'name' => $person->displayName,
            'held' => $held,
            'limits' => $limits,
            'grid' => $grid,
            'given' => array_keys($sources),
            'sources' => $sources,
        ])->render());
    }

    /**
     * Where a person holds one permission from, as the right of an opened permission says it: "From
     * Treasurer, Board member", then each certification with until when it counts and where it gives it,
     * "Member" where good standing gives it, and, where only a limited holding gives it, "In the Wood shop".
     *
     * @param  PersonPermission  $permission  What they hold, with its sources.
     * @param  LimitChoices  $limits  The records the holdings are limited to, by which each is named.
     */
    private static function source(PersonPermission $permission, LimitChoices $limits): string
    {
        $from = array_map(static fn (Reference $role): string => $role->name, $permission->roles);
        foreach ($permission->certifications as $certification) {
            $limit = PowerWords::givenWithin($certification->within);
            $from[] = PowerWords::certificationSource($certification->name, $certification->countsUntil).($limit === '' ? '' : ', '.$limit);
        }
        $parts = $from === [] ? [] : ['From '.implode(', ', $from)];
        if ($permission->grantedInGoodStanding) {
            $parts[] = 'Member';
        }
        $within = [];
        foreach ($permission->limitedTo as $limit) {
            $name = $limits->nameOf($limit);
            $within[] = 'In '.($name === null ? HoldingLimitWords::one($limit) : 'the '.$name);
        }
        if ($within !== []) {
            $parts[] = implode(', ', $within);
        }

        return implode('. ', $parts);
    }
}
