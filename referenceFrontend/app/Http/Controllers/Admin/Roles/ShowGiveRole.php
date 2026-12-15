<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\RoleLimitChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}/give`: the form that gives a person a role, until a time or until
 * it is ended (docs/design.md PRM-4, PRM-6, PRM-7). It is a form's own page: the person's roles open it
 * in a modal over themselves, and it is a page of its own with script off. The roles offered are the
 * API's (`listRoles`); the person's name is read where the caller may read it, and otherwise the form
 * names nobody. A person the API does not find is not found here either, so the form is never drawn
 * for an id nobody has. Reaches offers Everything, or one of the areas the caller may see, drawn as
 * their tree (D126, D285), the programs or the mailing lists the API answers (PRM-5, {@see RoleLimitChoices});
 * a group whose read is refused says so. Which limit the role can take is the API's to say when it is given.
 *
 * Who is calling is read first, alone; then the organization the frame draws, the roles, the person and
 * the three groups of Reaches are read together ({@see ApiPool}), and a later page of the areas after.
 */
final readonly class ShowGiveRole
{
    /** The most roles the form offers: the largest page a list gives (SEC-48). */
    private const int ROLES_OFFERED = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $caller  Who is calling, read first.
     * @param  OrganizationTime  $organization  The organization the frame draws, read with the rest.
     * @param  AdminResponses  $responses  The page when the API refuses the roles.
     * @param  RoleLimitChoices  $limits  The records a holding may be limited to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $caller,
        private OrganizationTime $organization,
        private AdminResponses $responses,
        private RoleLimitChoices $limits,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        $this->caller->token();
        $this->organization->ask();
        $rolesAsked = $this->pool->listRoles(null, self::ROLES_OFFERED);
        $personAsked = $this->pool->readPerson($personId);
        $this->limits->ask();
        $this->pool->send();
        $roles = $rolesAsked->answer();
        if ($roles instanceof Refusal) {
            return $this->responses->refusedPage($roles, 'listRoles', 'Give a role');
        }
        $person = $personAsked->answer();
        if ($person instanceof Refusal && $person->error->code === RefusalCode::NotFound->value) {
            return $this->responses->refusedPage($person, 'readPerson', 'Give a role');
        }

        return new Response($this->views->make('admin.roles.give', [
            'personId' => $personId,
            'name' => $person instanceof Refusal ? null : $person->displayName,
            'roles' => $roles->items,
            'limits' => $this->limits->all(),
        ])->render());
    }
}
