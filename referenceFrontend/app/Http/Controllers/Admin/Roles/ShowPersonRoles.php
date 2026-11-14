<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}`: the roles one person holds, with the end of each and the way to
 * change or end it; what the person may do and which role gives each; and the form that gives them a
 * role (docs/design.md PRM-4, PRM-6, PRM-7, PRM-8). Each list pages apart by its own cursor. The
 * person's name is read where the caller may read it, and otherwise the page names nobody. An answer
 * the page cannot read is shown as the refusal `unexpected`, never as an error page.
 */
final readonly class ShowPersonRoles
{
    /** The most roles the give form offers: the largest page a list gives (SEC-48). */
    private const int ROLES_OFFERED = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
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
        $roles = $this->api->listRoles(null, self::ROLES_OFFERED);
        $person = $this->api->readPerson($personId);

        return new Response($this->views->make('admin.roles.person', [
            'personId' => $personId,
            'name' => $person instanceof Refusal ? null : $person->name,
            'held' => $held,
            'permissions' => $permissions,
            'roles' => $roles instanceof Refusal ? [] : $roles->items,
        ])->render());
    }
}
