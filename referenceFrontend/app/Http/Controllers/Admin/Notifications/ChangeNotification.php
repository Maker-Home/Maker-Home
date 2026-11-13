<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeNotificationRequest;
use App\ApiClient\Channel;
use App\ApiClient\Notification;
use App\ApiClient\NotificationWording;
use App\ApiClient\Omitted;
use App\ApiClient\SharedPlace;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProofFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sends a notification's changed wording and shared places (docs/design.md NTF-1, SLK-5, SLK-9), by
 * `changeNotification`, which asks for a recent fresh proof. The wording of every channel the form shows
 * is sent when any of it changed, and the shared places when they changed; with nothing changed nothing
 * is sent. The API refuses wording that would put something personal in a shared place, in its own
 * words.
 */
final readonly class ChangeNotification
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call.
     * @param  AdminFeedback  $feedback  What the page says when nothing changed.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send what changed.
     *
     * @param  Request  $request  The form, with `wording[<channel>][subject|body]` and `places[<n>][providerId|place]`.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse|Response
    {
        $notification = $this->api->readNotification($notificationKey);
        if (! $notification instanceof Notification) {
            return $this->answers->unreadable($notification, 'readNotification', 'Notification');
        }
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey]);
        $wording = self::wordingSent(FormInput::group($request, 'wording'));
        $places = self::placesSent(FormInput::group($request, 'places'));
        $body = self::changes($notification, $wording, $places);
        if ($body === null) {
            $this->feedback->done('Nothing was changed.');

            return new RedirectResponse($page, 303);
        }

        return $this->answers->settle(
            $this->api->changeNotification($notificationKey, $body),
            'changeNotification',
            $page,
            'The notification was saved.',
            new ProofFor(['notificationKey' => $notificationKey], $request),
        );
    }

    /**
     * The operation's body: the wording when any channel's differs from what is saved, and the shared
     * places when they differ.
     *
     * @param  Notification  $notification  The notification as saved.
     * @param  array<string, array{subject: ?string, body: string}>  $wording  The wording sent, by channel.
     * @param  list<array{providerId: string, place: string}>  $places  The shared places sent.
     * @return ?ChangeNotificationRequest Null when nothing differs.
     */
    public static function changes(Notification $notification, array $wording, array $places): ?ChangeNotificationRequest
    {
        $saved = [];
        foreach ($notification->wording as $channelWording) {
            $saved[$channelWording->channel->value] = ['subject' => $channelWording->subject, 'body' => $channelWording->body];
        }
        $sentWording = [];
        $wordingChanged = false;
        foreach ($wording as $channelName => $text) {
            $channel = Channel::tryFrom($channelName);
            if ($channel === null) {
                continue;
            }
            $sentWording[] = new NotificationWording($channel, $text['subject'], $text['body']);
            $wordingChanged = $wordingChanged || ($saved[$channelName] ?? null) !== $text;
        }
        $savedPlaces = array_map(static fn (SharedPlace $place): array => ['providerId' => $place->providerId, 'place' => $place->place], $notification->sharedPlaces);
        $placesChanged = $places !== $savedPlaces;
        if (! $wordingChanged && ! $placesChanged) {
            return null;
        }

        return new ChangeNotificationRequest(
            $wordingChanged ? $sentWording : Omitted::Field,
            $placesChanged ? array_map(static fn (array $place): SharedPlace => new SharedPlace($place['providerId'], $place['place']), $places) : Omitted::Field,
        );
    }

    /**
     * The wording the form sent, by channel: a subject only where the form had a field for it.
     *
     * @param  array<array-key, mixed>  $sent  The form's `wording`: `subject` and `body` texts by channel.
     * @return array<string, array{subject: ?string, body: string}>
     */
    public static function wordingSent(array $sent): array
    {
        $wording = [];
        foreach ($sent as $channelName => $text) {
            if (! is_array($text) || ! is_string($text['body'] ?? null)) {
                continue;
            }
            $wording[(string) $channelName] = ['subject' => is_string($text['subject'] ?? null) ? $text['subject'] : null, 'body' => $text['body']];
        }

        return $wording;
    }

    /**
     * The shared places the form sent, in order: a row left empty is left out, a row half filled is sent
     * as it is, for the API to say what is missing.
     *
     * @param  array<array-key, mixed>  $sent  The form's `places`: a list of `providerId` and `place` texts.
     * @return list<array{providerId: string, place: string}>
     */
    public static function placesSent(array $sent): array
    {
        $places = [];
        foreach ($sent as $row) {
            if (! is_array($row)) {
                continue;
            }
            $providerId = is_string($row['providerId'] ?? null) ? $row['providerId'] : '';
            $place = is_string($row['place'] ?? null) ? $row['place'] : '';
            if ($providerId !== '' || $place !== '') {
                $places[] = ['providerId' => $providerId, 'place' => $place];
            }
        }

        return $places;
    }
}
