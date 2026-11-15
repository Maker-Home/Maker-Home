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
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\PermissionMeanings;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}`: the roles one person holds, with the end of each and the way to
 * change or end it; what the person may do and which role gives each; and the way to give them a role,
 * whose form is a page of its own ({@see ShowGiveRole}) shown in a modal (docs/design.md PRM-4, PRM-6,
 * PRM-7, PRM-8). Each list pages apart by its own cursor. The
 * person's name is read where the caller may read it, and otherwise the page names nobody. An answer
 * the page cannot read is shown as the refusal `unexpected`, never as an error page. Each permission
 * is named by its meaning in the catalogue, or by its key where the catalogue cannot be read. Giving, changing
 * and ending a role are offered to a holder of the global admin permission alone, which each asks (PRM-7).
 */
final readonly class ShowPersonRoles
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  What the signed-in person may do, which offers the changes.
     * @param  PermissionCatalogue  $catalogue  What each permission the person has lets them do.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
        private CurrentPerson $person,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with each list's cursor in its query.
     * @param  string  $personId  The person's id.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        try {
            $held = $this->api->listPersonGivenRoles($personId, FormInput::query($request, 'cursor'));
        } catch (UnexpectedAnswer $failure) {
            $held = UnreadableAnswer::of($failure);
        }
        if ($held instanceof Refusal) {
            return $this->answers->refusedPage($held, 'listPersonGivenRoles', 'A person\'s roles');
        }
        $permissions = $this->api->listPersonPermissions($personId, FormInput::query($request, 'permissionsCursor'));
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPersonPermissions', 'A person\'s roles');
        }
        $person = $this->api->readPerson($personId);

        return new Response($this->views->make('admin.roles.person', [
            'personId' => $personId,
            'name' => $person instanceof Refusal ? null : $person->name,
            'held' => $held,
            'permissions' => $permissions,
            'meanings' => PermissionMeanings::of($this->catalogue->all()),
            'mayChange' => $this->person->holds(PermissionKey::SystemGlobalAdmin),
        ])->render());
    }
}
