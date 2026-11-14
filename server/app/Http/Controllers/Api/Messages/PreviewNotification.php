<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\Messages\PreviewNotificationRequest;
use App\Http\Resources\Messages\NotificationPreview;
use App\Services\Notifications\NotificationWordings;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\WordingRenderer;
use App\Support\Refusal;

/**
 * Preview one version of a notification as it would be sent (docs/design.md NTF-1, D201), the long or the
 * short, with the saved wording or with wording of that version not yet saved, filled in with its
 * made-up values. Nothing is sent and nothing is stored.
 */
final readonly class PreviewNotification
{
    /**
     * @param  NotificationWordings  $wordings  The saved wording.
     * @param  WordingRenderer  $renderer  Fills it in.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private WordingRenderer $renderer,
    ) {}

    /**
     * The preview.
     *
     * @param  PreviewNotificationRequest  $request  The version and the wording.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return NotificationPreview|Refusal A refusal with code `malformed` for a version none of the
     *                                     notification's channels carries, wording of the version not
     *                                     previewed, wording that names a value the notification does
     *                                     not have, or a subject its version does not take.
     */
    public function __invoke(PreviewNotificationRequest $request, NotificationEntry $notificationKey): NotificationPreview|Refusal
    {
        $version = $request->version();
        if (! $notificationKey->carries($version)) {
            return StandardRefusals::malformed(['version' => "The notification has no {$version->value} version: none of its channels carries it."]);
        }
        $wording = null;
        foreach ($request->wordings() as $sent) {
            if ($sent->version !== $version) {
                return StandardRefusals::malformed([NotificationWordings::fieldOf($sent->version) => 'Only wording of the version previewed is sent.']);
            }
            $problems = NotificationWordings::problemsOf($notificationKey, $sent);
            if ($problems !== []) {
                return StandardRefusals::malformed($problems);
            }
            $wording = $sent;
        }
        $rendered = $this->renderer->render($wording ?? $this->wordings->wordingOf($notificationKey, $version), $notificationKey->samples);

        return new NotificationPreview($version, $rendered->subject, $rendered->text);
    }
}
