<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\NotificationLongVersionInput;
use App\ApiClient\NotificationPreview;
use App\ApiClient\NotificationShortVersionInput;
use App\ApiClient\Omitted;
use App\ApiClient\PreviewNotificationRequest;
use App\ApiClient\RefusalCode;
use App\ApiClient\WordingVersion;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\NotificationVersions;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/notifications/{notificationKey}/previews`: Preview in More on a notification's page
 * ({@see ShowNotification}), which previews one version (docs/design.md NTF-1, D201) by `previewNotification`:
 * its button sends the page's form to this address, so the version's wording goes as it stands in the form,
 * saved or not, and the page is drawn again with the wording typed and what would be sent in a section after
 * the form. Nothing is sent and nothing is stored, so it is a press that only shows (data-mh-shows-only) and
 * acts in place, redrawing the head and the preview ({@see ShowNotification::PREVIEW_PARTS}). The form is marked
 * sent back, so it keeps the version tag it was sent with. A refusal is drawn at the form, with what was typed.
 */
final readonly class PreviewNotification
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  A refusal sent back to the page.
     * @param  FormOutcome  $outcome  Keeps the preview for the page, and draws the form again.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Preview it.
     *
     * @param  Request  $request  The wording form, with `previewVersion` naming the version.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse
    {
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey, ...OpenedFrom::kept($request)]);
        $version = WordingVersion::tryFrom(FormInput::sent($request, 'previewVersion') ?? '');
        if ($version === null) {
            return $this->responses->back(new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose the version to preview.'), $page);
        }
        $wording = ChangeNotification::wordingSent($request->request->all());
        $typed = $wording[NotificationVersions::field($version)] ?? null;
        $response = $this->api->previewNotification($notificationKey, new PreviewNotificationRequest(
            $version,
            $version === WordingVersion::Long && $typed !== null ? new NotificationLongVersionInput((string) $typed['subject'], $typed['body']) : Omitted::Field,
            $version === WordingVersion::Short && $typed !== null ? new NotificationShortVersionInput($typed['body']) : Omitted::Field,
        ));
        $kept = ChangeNotification::typed($wording);
        if (! $response instanceof NotificationPreview) {
            return $this->responses->refused($response, 'previewNotification', $page, null, $kept, ChangeNotification::FORM);
        }
        $this->outcome->keep(ShowNotification::PREVIEW, [
            'version' => NotificationVersions::name($response->version),
            'subject' => $response->subject,
            'body' => $response->body,
        ]);

        return $this->outcome->shownAgain($request, ChangeNotification::FORM, $page.'#notificationPreviewSection', $kept);
    }
}
