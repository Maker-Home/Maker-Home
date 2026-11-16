<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/roles/{roleId}`: retire a role (`retireRole`, docs/design.md PRM-3), which asks for a
 * reauthentication each time. The API refuses a role someone still holds.
 */
final readonly class RetireRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the roles, or back to the role.
     * @param  UrlGenerator  $urls  The roles' page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Retire the role.
     *
     * @param  Request  $request  The form.
     * @param  string  $roleId  The role's id.
     */
    public function __invoke(Request $request, string $roleId): RedirectResponse
    {
        $retired = $this->api->retireRole($roleId);
        if ($retired instanceof Refusal) {
            return $this->answers->actionRefused($retired, 'retireRole', ['roleId' => $roleId], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.index'), 'The role was deleted.');
    }
}
