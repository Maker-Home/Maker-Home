<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/roles/{roleId}`: retire a role (`retireRole`, docs/design.md PRM-3), which asks for a
 * reauthentication each time. The API refuses a role someone still holds, which goes back to the role's page in
 * the server's words. It goes with the role's version tag the box was drawn with ({@see RecordTags}). The role's
 * page it goes back to keeps where it was opened from; once the role is deleted the browser goes to that place
 * where it is a page of the admin screens ({@see OpenedFrom::afterGone()}), and to the roles otherwise.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RetireRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  On to the roles, or back to the role.
     * @param  UrlGenerator  $urls  The roles' page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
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
        $backTo = $this->urls->route('admin.roles.show', ['roleId' => $roleId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('retireRole', $request, $backTo);
        }
        $retired = $this->api->retireRole($roleId, $etag);
        if ($retired instanceof Refusal) {
            return $this->responses->actionRefused($retired, 'retireRole', ['roleId' => $roleId], $request, $backTo);
        }

        return $this->responses->to($this->urls->to(OpenedFrom::afterGone($request, $this->urls->route(RoleList::ROUTE, [], false))));
    }
}
