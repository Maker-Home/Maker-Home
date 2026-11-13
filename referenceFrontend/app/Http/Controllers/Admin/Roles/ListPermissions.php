<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/permissions`: the catalogue of permissions, a page at a time (docs/design.md PRM-1,
 * PRM-2, PRM-8): each with its area, its level or that it stands apart, what it means, and a link to who
 * holds it.
 */
final readonly class ListPermissions
{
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
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $permissions = $this->api->listPermissions(FormInput::query($request, 'cursor'));
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPermissions', 'Permissions');
        }

        return new Response($this->views->make('admin.roles.permissions', ['permissions' => $permissions])->render());
    }
}
