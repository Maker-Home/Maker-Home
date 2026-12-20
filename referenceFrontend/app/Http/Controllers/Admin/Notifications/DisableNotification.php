<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/notifications/{notificationKey}/disable`: turns a notification off for the whole organization
 * (docs/design.md NTF-1, MIG-42), by `disableNotification`, with the notification's version tag as the page read
 * it, which asks for a reauthentication each time. It redraws the head and the form in place
 * ({@see ShowNotification::DETAILS}), since the notification's tag moves with it, keeping where the page was
 * opened from; a refusal is the page's notice, in the server's words, or the dialog that confirms it is you.
 */
final readonly class DisableNotification
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  UrlGenerator  $urls  The page's address.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the notification's tag.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse
    {
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('disableNotification', $page, [RecordTags::FIELD => '']);
        }

        return $this->responses->settleShown(
            $this->api->disableNotification($notificationKey, $etag),
            'disableNotification',
            $page,
            ShowNotification::DETAILS,
            new ReauthenticationFor(['notificationKey' => $notificationKey], $request),
            [RecordTags::FIELD => $etag],
        );
    }
}
