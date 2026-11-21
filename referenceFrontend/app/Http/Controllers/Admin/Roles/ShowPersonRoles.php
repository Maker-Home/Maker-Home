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
use App\Services\Admin\RoleLimitChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\PermissionMeanings;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}`: the roles one person holds, with what each is limited to, its end
 * and the way to change it ({@see ShowChangeGivenRole}, in a modal) or end it; what the person may do and which role gives each; and the way to give them a role,
 * whose form is a page of its own ({@see ShowGiveRole}) shown in a modal (docs/design.md PRM-4, PRM-6,
 * PRM-5, PRM-7, PRM-8). A holding's limit is named from the areas, courses or mailing lists the page reads,
 * each only where a holding is limited to one of its type ({@see RoleLimitChoices::forHoldings()}). The roles held now are the person's own record's, which carries them whole; what they
 * may do pages by its own cursor. An answer
 * the page cannot read is shown as the refusal `unexpected`, never as an error page. Each permission
 * is named by its meaning in the catalogue, or by its key where the catalogue cannot be read. Giving, changing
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
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  What the signed-in person may do, which offers the changes.
     * @param  PermissionCatalogue  $catalogue  What each permission the person has lets them do.
     * @param  RoleLimitChoices  $limits  The records the holdings are limited to, by which each is named.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
        private CurrentPerson $person,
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
        try {
            $person = $this->api->readPerson($personId);
        } catch (UnexpectedAnswer $failure) {
            $person = UnreadableAnswer::of($failure);
        }
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', 'A person\'s roles');
        }
        $permissions = $this->api->listPersonPermissions($personId, FormInput::query($request, 'permissionsCursor'));
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPersonPermissions', 'A person\'s roles');
        }

        $held = $person->roles ?? [];

        return new Response($this->views->make('admin.roles.person', [
            'personId' => $personId,
            'name' => $person->displayName,
            'held' => $held,
            'limits' => $this->limits->forHoldings($held),
            'permissions' => $permissions,
            'meanings' => PermissionMeanings::of($this->catalogue->all()),
            'mayChange' => $this->person->holds(PermissionKey::SystemGlobalAdmin),
        ])->render());
    }
}
