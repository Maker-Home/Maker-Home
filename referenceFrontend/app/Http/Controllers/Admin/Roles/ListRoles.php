<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles`: the roles, a page at a time by the API's cursor (docs/design.md PRM-3), each with
 * its level in every area. Making a role and giving one are offered to a holder of the global admin
 * permission alone, which both operations ask (PRM-7).
 */
final readonly class ListRoles
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  What the signed-in person may do, which offers the changes.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
        private CurrentPerson $person,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $roles = $this->api->listRoles(FormInput::query($request, 'cursor'));
        if ($roles instanceof Refusal) {
            return $this->answers->refusedPage($roles, 'listRoles', 'Roles');
        }

        return new Response($this->views->make('admin.roles.index', ['roles' => $roles, 'mayChange' => $this->person->holds(PermissionKey::SystemGlobalAdmin)])->render());
    }
}
