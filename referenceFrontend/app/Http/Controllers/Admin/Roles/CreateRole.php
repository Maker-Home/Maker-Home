<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateRoleRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/roles`: make a role (`createRole`, docs/design.md PRM-3, PRM-7), which asks for a fresh
 * proof each time.
 */
final readonly class CreateRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the role, or back to the form.
     * @param  UrlGenerator  $urls  The role's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Make the role.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $levels = RoleForm::levels($request);
        if ($levels instanceof ShownRefusal) {
            return $this->answers->back($levels, $request);
        }
        $made = $this->api->createRole(new CreateRoleRequest(
            FormInput::text($request, 'name'),
            $levels,
            FormInput::values($request, RoleForm::APART),
        ));
        if ($made instanceof Refusal) {
            return $this->answers->actionRefused($made, 'createRole', [], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.show', ['roleId' => $made->id]), 'The role was made.');
    }
}
