<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles`: the roles, a page at a time by the API's cursor (docs/design.md PRM-3), each with
 * a count for each area of the permissions it holds there of those a role can be given, "65 of 71", and
 * the badge All for a role with All permissions. Making a role and giving one are offered to a holder of the global admin
 * permission alone, which both operations ask (PRM-7).
 */
final readonly class ListRoles
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  PermissionCatalogue  $catalogue  The grid each role's counts are of.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $roles = $this->api->listRoles(FormInput::query($request, 'cursor'), returnTotalSize: true);
        if ($roles instanceof Refusal) {
            return $this->answers->refusedPage($roles, 'listRoles', 'Roles');
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->answers->refusedPage($grid, 'listPermissions', 'Roles');
        }

        return new Response($this->views->make('admin.roles.index', ['roles' => $roles, 'grid' => $grid])->render());
    }
}
