<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\NotificationGroup;
use App\ApiClient\Omitted;
use App\ApiClient\SetSettingRequest;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\NotificationGroupSwitch;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/notification-groups/{group}`: Enable or Disable of a group of notifications on the catalogue
 * (docs/design.md NTF-1, MIG-42), by `setSetting` on the group's switch, with the switch's version tag as the
 * page read it, which asks for a reauthentication each time. It redraws the groups in place
 * ({@see ShowNotifications::GROUPS}), on the page of the catalogue the press was made on; a refusal is the
 * page's notice, in the server's words, or the dialog that confirms it is you.
 */
final readonly class SwitchNotificationGroup
{
    /** The form's field that says which way: `1` to turn the group on, `0` to turn it off. */
    public const string ON = 'on';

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
     * @param  Request  $request  The form: `on`, the switch's tag, and the catalogue's `cursor` where the page had one.
     * @param  string  $group  The group, from the path, which the route holds to the groups there are.
     */
    public function __invoke(Request $request, string $group): RedirectResponse
    {
        $cursor = $request->input('cursor');
        $page = $this->urls->route('admin.notifications', is_string($cursor) && $cursor !== '' ? ['cursor' => $cursor] : []);
        $settingKey = NotificationGroupSwitch::settingKey(NotificationGroup::from($group));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('setSetting', $page);
        }

        return $this->responses->settleShown(
            $this->api->setSetting($settingKey, new SetSettingRequest($request->input(self::ON) === '1', Omitted::Field), $etag),
            'setSetting',
            $page,
            ShowNotifications::GROUPS,
            new ReauthenticationFor(['settingKey' => $settingKey], $request),
            [RecordTags::FIELD => $etag],
        );
    }
}
