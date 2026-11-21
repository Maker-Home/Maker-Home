<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeRoleRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/roles/{roleId}`: change a role's name, levels and permissions that stand apart
 * (`changeRole`, docs/design.md PRM-3, PRM-7), which asks for a reauthentication each time. The form sends
 * all three, and what the role needs where the form drew it ({@see RoleNeeds}), as they stand on the
 * page, with the version tag of the role the step before saving read ({@see RecordTags}).
 */
final readonly class ChangeRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the role.
     * @param  UrlGenerator  $urls  The role's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change the role.
     *
     * @param  Request  $request  The form.
     * @param  string  $roleId  The role's id.
     */
    public function __invoke(Request $request, string $roleId): RedirectResponse
    {
        $levels = RoleForm::levels($request);
        if ($levels instanceof ShownRefusal) {
            return $this->answers->back($levels, $request);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('changeRole', $request);
        }
        $changed = $this->api->changeRole($roleId, new ChangeRoleRequest(
            name: FormInput::text($request, 'name'),
            levels: $levels,
            permissionsApart: FormInput::values($request, RoleForm::APART),
            needsCertifications: RoleNeeds::sent($request),
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->answers->actionRefused($changed, 'changeRole', ['roleId' => $roleId], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.show', ['roleId' => $roleId]), 'The role was changed.');
    }
}
