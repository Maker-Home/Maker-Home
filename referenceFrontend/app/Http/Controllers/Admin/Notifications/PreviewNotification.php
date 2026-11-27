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
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\NotificationVersions;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Previews one version of a notification (docs/design.md NTF-1, D201), by `previewNotification`: the
 * wording form's button for a version sends that version's wording as it stands in the form, saved or
 * not, and the form's own page ({@see ShowNotificationForm}) is drawn again with the wording typed and what
 * would be sent under it. Nothing is sent and nothing is stored. The form is marked sent back, so it keeps
 * the version tag it was sent with and, opened in a modal, is drawn again there
 * (App\Http\Middleware\AnswerModal).
 */
final readonly class PreviewNotification
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  A refusal sent back to the page.
     * @param  AdminFeedback  $feedback  Keeps the preview for the page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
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
        $page = $this->urls->route('admin.notifications.edit', ['notificationKey' => $notificationKey]);
        $version = WordingVersion::tryFrom(FormInput::sent($request, 'previewVersion') ?? '');
        if ($version === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the version to preview.'), $page);
        }
        $wording = ChangeNotification::wordingSent($request->request->all());
        $typed = $wording[NotificationVersions::field($version)] ?? null;
        $answer = $this->api->previewNotification($notificationKey, new PreviewNotificationRequest(
            $version,
            $version === WordingVersion::Long && $typed !== null ? new NotificationLongVersionInput((string) $typed['subject'], $typed['body']) : Omitted::Field,
            $version === WordingVersion::Short && $typed !== null ? new NotificationShortVersionInput($typed['body']) : Omitted::Field,
        ));
        $kept = ChangeNotification::typed($wording);
        if (! $answer instanceof NotificationPreview) {
            return $this->answers->settle($answer, 'previewNotification', $page, '', null, $kept);
        }
        $this->feedback->keep(ShowNotification::PREVIEW, [
            'version' => NotificationVersions::name($answer->version),
            'subject' => $answer->subject,
            'body' => $answer->body,
        ]);
        $this->answers->keepTyped($kept);
        $this->feedback->sentBack(ChangeNotification::FORM);

        return new RedirectResponse($page.'#preview', 303);
    }
}
