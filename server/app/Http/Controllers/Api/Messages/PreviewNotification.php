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
 * Preview a notification as it would be sent on one channel (docs/design.md NTF-1), with the saved
 * wording or with wording not yet saved, filled in with its made-up values. Nothing is sent and nothing
 * is stored.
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
     * @param  PreviewNotificationRequest  $request  The channel and the wording.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return NotificationPreview|Refusal A refusal with code `malformed` for a channel the notification
     *                                     does not use, wording for another channel, wording that names
     *                                     a value the notification does not have, or a subject its
     *                                     channel does not take.
     */
    public function __invoke(PreviewNotificationRequest $request, NotificationEntry $notificationKey): NotificationPreview|Refusal
    {
        $channel = $request->channel();
        if (! $notificationKey->uses($channel)) {
            return StandardRefusals::malformed(['channel' => 'The notification does not use this channel.']);
        }
        $wording = $request->wording();
        if ($wording !== null && $wording->channel !== $channel) {
            return StandardRefusals::malformed(['wording.channel' => 'The wording is for the channel previewed.']);
        }
        if ($wording !== null && $notificationKey->unknownParameters($wording) !== []) {
            return StandardRefusals::malformed(['wording.body' => 'This names a value the notification does not have: '.implode(', ', $notificationKey->unknownParameters($wording)).'.']);
        }
        if ($wording !== null && $notificationKey->subjectProblem($wording) !== null) {
            return StandardRefusals::malformed(['wording.subject' => (string) $notificationKey->subjectProblem($wording)]);
        }
        $rendered = $this->renderer->render($wording ?? $this->wordings->wordingOf($notificationKey, $channel), $notificationKey->samples);

        return new NotificationPreview($channel, $rendered->subject, $rendered->text);
    }
}
