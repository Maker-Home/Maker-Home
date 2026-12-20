<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\NotificationGroup;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/notification-groups/{group}/disable`: Disable all on a group on the catalogue, which turns every
 * notification of the group that has a switch off for the whole organization (docs/design.md NTF-1, MIG-42),
 * by `disableNotificationGroup`, which asks for a reauthentication each time. It redraws the groups and the list
 * in place ({@see ShowNotifications::GROUPS_AND_LIST}), on the page of the catalogue the press was made on; a
 * refusal is the page's notice, in the server's words, or the dialog that confirms it is you.
 */
final readonly class DisableNotificationGroup
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  UrlGenerator  $urls  The catalogue's address.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the catalogue's `cursor` where the page had one.
     * @param  string  $group  The group, from the path, which the route holds to the groups there are.
     */
    public function __invoke(Request $request, string $group): RedirectResponse
    {
        $cursor = $request->input('cursor');
        $page = $this->urls->route('admin.notifications', is_string($cursor) && $cursor !== '' ? ['cursor' => $cursor] : []);

        return $this->responses->settleShown(
            $this->api->disableNotificationGroup(NotificationGroup::from($group)),
            'disableNotificationGroup',
            $page,
            ShowNotifications::GROUPS_AND_LIST,
            new ReauthenticationFor(['notificationGroupKey' => $group], $request),
        );
    }
}
