<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/roles/{roleId}`: retire a role (`retireRole`, docs/design.md PRM-3), which asks for a
 * reauthentication each time. The API refuses a role someone still holds. It goes with the role's version
 * tag the box was drawn with ({@see RecordTags}).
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
        $backTo = $this->urls->route('admin.roles.show', ['roleId' => $roleId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('retireRole', $request, $backTo);
        }
        $retired = $this->api->retireRole($roleId, $etag);
        if ($retired instanceof Refusal) {
            return $this->answers->actionRefused($retired, 'retireRole', ['roleId' => $roleId], $request, $backTo);
        }

        return $this->answers->done($this->urls->route('admin.roles.index'), 'The role was deleted.');
    }
}
