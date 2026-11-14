<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Channel;
use App\ApiClient\NotificationPreview;
use App\ApiClient\NotificationWordingInput;
use App\ApiClient\Omitted;
use App\ApiClient\PreviewNotificationRequest;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IntegrationWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Previews a notification on one channel (docs/design.md NTF-1), by `previewNotification`: the wording
 * form's button for a channel sends that channel's wording as it stands in the form, saved or not, and
 * the page shows what would be sent. Nothing is sent and nothing is stored; the wording typed is put
 * back in the form.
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
     * @param  Request  $request  The wording form, with `previewChannel` naming the channel.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse
    {
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey]);
        $channel = Channel::tryFrom(FormInput::sent($request, 'previewChannel') ?? '');
        if ($channel === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the channel to preview.'), $page);
        }
        $wording = ChangeNotification::wordingSent(FormInput::group($request, 'wording'));
        $typed = $wording[$channel->value] ?? null;
        $answer = $this->api->previewNotification($notificationKey, new PreviewNotificationRequest(
            $channel,
            $typed === null ? Omitted::Field : new NotificationWordingInput($channel, $typed['subject'], $typed['body']),
        ));
        $kept = ['wording' => array_map(static fn (array $text): array => array_filter($text, is_string(...)), $wording)];
        if (! $answer instanceof NotificationPreview) {
            return $this->answers->settle($answer, 'previewNotification', $page, '', null, $kept);
        }
        $this->feedback->keep(ShowNotification::PREVIEW, [
            'channel' => IntegrationWords::channel($answer->channel),
            'subject' => $answer->subject,
            'body' => $answer->body,
        ]);
        $this->answers->keepTyped($kept);

        return new RedirectResponse($page.'#preview', 303);
    }
}
