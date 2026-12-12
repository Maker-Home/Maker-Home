<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\GivenRole;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\RoleLimitChoices;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\UnreadableResponse;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}/{givenRoleId}/change`: the form that changes one holding of a role,
 * what it is limited to and when it ends (docs/design.md PRM-5, PRM-6, PRM-7). It is a form's own page: the
 * person's roles open it in a modal over themselves, and it is a page of its own with script off. The
 * holding is drawn from the person's own record (`readPerson`'s `roles`), with its version tag; a holding
 * the record does not hold is not found. Reaches offers what giving a role offers ({@see RoleLimitChoices}),
 * the holding's limit chosen. Who is calling is read first, alone; then the organization the frame draws,
 * the person and the three groups of Reaches are read together ({@see ApiPool}), and a later page of the
 * areas after.
 */
final readonly class ShowChangeGivenRole
{
    /** The title of the page where the holding cannot be drawn. */
    private const string TITLE = 'Change a role';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $caller  Who is calling, read first.
     * @param  OrganizationTime  $organization  The organization the frame draws, read with the rest.
     * @param  AdminResponses  $responses  The page when the API refuses, or the holding is not found.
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
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $givenRoleId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $givenRoleId): Response
    {
        $this->caller->token();
        $this->organization->ask();
        $personAsked = $this->pool->readPerson($personId);
        $this->limits->ask();
        $this->pool->send();
        try {
            $person = $personAsked->answer();
        } catch (UnexpectedAnswer $failure) {
            $person = UnreadableResponse::of($failure);
        }
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', self::TITLE);
        }
        $holding = array_find($person->roles ?? [], static fn (GivenRole $held): bool => $held->id === $givenRoleId);
        if (! $holding instanceof GivenRole) {
            return $this->responses->shownRefusedPage(new ShownRefusal(RefusalCode::NotFound->value, 'There is no such role among their roles.'), self::TITLE);
        }

        return new Response($this->views->make('admin.roles.change', [
            'personId' => $personId,
            'name' => $person->displayName,
            'holding' => $holding,
            'limits' => $this->limits->all(),
            'etag' => RecordTags::forForm($request, ChangeGivenRole::FORM, $holding->etag),
        ])->render());
    }
}
