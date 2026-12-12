<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/roles/people/{personId}/{roleGrantId}`: end a person's role now (`endRoleGrant`,
 * docs/design.md PRM-7, SEC-21), which asks for a reauthentication each time. The API refuses one's own and
 * the last system admin's.
 */
final readonly class EndRoleGrant
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the person.
     * @param  UrlGenerator  $urls  The person's roles.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * End the role.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id.
     * @param  string  $roleGrantId  The holding's id.
     */
    public function __invoke(Request $request, string $personId, string $roleGrantId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.person', ['personId' => $personId]);
        $ended = $this->api->endRoleGrant($personId, $roleGrantId);
        if ($ended instanceof Refusal) {
            return $this->responses->actionRefused($ended, 'endRoleGrant', ['personId' => $personId, 'roleGrantId' => $roleGrantId], $request, $backTo, ShowPersonRoles::endForm($roleGrantId));
        }

        return $this->responses->shown($this->urls->route('admin.roles.person', ['personId' => $personId]), ShowPersonRoles::HELD);
    }
}
