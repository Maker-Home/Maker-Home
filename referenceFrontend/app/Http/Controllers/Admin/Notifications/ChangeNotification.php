<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeNotificationRequest;
use App\ApiClient\Channel;
use App\ApiClient\Notification;
use App\ApiClient\NotificationWordingInput;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalError;
use App\ApiClient\SharedPlace;
use App\ApiClient\SharedPlaceInput;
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
 * `changeNotification`, which asks for a recent fresh proof. The form carries the wording of each channel
 * and the shared places as the page drew them (`drawn[...]`), and only what the person changed from that
 * is sent: the wording of each channel whose subject or body differs, alone, and the shared places when
 * they differ; never what another admin changed since the page was drawn. What the form drew no value for
 * is compared with the notification as it stands, and shared places the form did not show are not sent.
 * With nothing changed nothing is sent. The API refuses wording that would put something personal in a shared place, in its own
 * words. It names a field at fault by its place in the list sent (`wording.0.body`, `sharedPlaces.1.place`),
 * so each is renamed to the field of the form it came from (`wording.email.body`, `places.2.place`)
 * before the page marks it, and what was typed is put back into the form.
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
     * @param  Request  $request  The form, with `wording[<channel>][subject|body]`, `places[<n>][providerId|place]`
     *                            and the same as drawn under `drawn[wording]` and `drawn[places]`, with
     *                            `drawn[placeCount]`, which says the places were drawn, none among them.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse|Response
    {
        $notification = $this->api->readNotification($notificationKey);
        if (! $notification instanceof Notification) {
            return $this->answers->unreadable($notification, 'readNotification', 'Notification');
        }
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey]);
        $sentPlaces = FormInput::group($request, 'places');
        $wording = self::wordingSent(FormInput::group($request, 'wording'));
        $places = array_key_exists('places', $request->request->all()) ? self::placesSent($sentPlaces) : null;
        $drawn = FormInput::group($request, 'drawn');
        $body = self::changes(
            $notification,
            $wording,
            $places,
            self::wordingSent(is_array($drawn['wording'] ?? null) ? $drawn['wording'] : []),
            isset($drawn['placeCount']) ? self::placesSent(is_array($drawn['places'] ?? null) ? $drawn['places'] : []) : null,
        );
        if ($body === null) {
            $this->feedback->done('Nothing was changed.');

            return new RedirectResponse($page, 303);
        }
        $answer = $this->api->changeNotification($notificationKey, $body);

        return $this->answers->settle(
            $answer instanceof Refusal ? self::fieldsOfTheForm($answer, $body, array_keys(self::placeRows($sentPlaces))) : $answer,
            'changeNotification',
            $page,
            'The notification was saved.',
            new ProofFor(['notificationKey' => $notificationKey], $request),
            [
                'wording' => array_map(static fn (array $text): array => array_filter($text, is_string(...)), $wording),
                'places' => self::placeRows($sentPlaces),
            ],
        );
    }

    /**
     * The refusal with each field it names by its place in the list sent renamed to the field of the
     * form it came from: a wording by its channel, a shared place by its row of the form.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  ChangeNotificationRequest  $body  What was sent.
     * @param  list<int|string>  $rows  The form's row of each shared place sent, in the order sent.
     */
    public static function fieldsOfTheForm(Refusal $refusal, ChangeNotificationRequest $body, array $rows): Refusal
    {
        $channels = $body->wording instanceof Omitted ? [] : array_map(static fn (NotificationWordingInput $wording): string => $wording->channel->value, $body->wording);
        $fields = [];
        foreach ($refusal->error->fields as $field => $message) {
            $field = (string) $field;
            if (preg_match('/^wording\.(\d+)\.(.+)$/', $field, $at) === 1 && isset($channels[(int) $at[1]])) {
                $field = 'wording.'.$channels[(int) $at[1]].'.'.$at[2];
            } elseif (preg_match('/^sharedPlaces\.(\d+)\.(.+)$/', $field, $at) === 1 && isset($rows[(int) $at[1]])) {
                $field = 'places.'.$rows[(int) $at[1]].'.'.$at[2];
            }
            $fields[$field] = $message;
        }
        $error = $refusal->error;

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission));
    }

    /**
     * The operation's body: the wording of each channel whose wording differs from what the page drew,
     * and the shared places when they differ from what it drew. Where the form drew a channel or the
     * places no value, they are compared with the notification as saved.
     *
     * @param  Notification  $notification  The notification as saved.
     * @param  array<string, array{subject: ?string, body: string}>  $wording  The wording sent, by channel.
     * @param  ?list<array{providerId: string, place: string}>  $places  The shared places sent; null where
     *                                                                   the form showed none.
     * @param  array<string, array{subject: ?string, body: string}>  $drawnWording  The wording the page drew, by channel.
     * @param  ?list<array{providerId: string, place: string}>  $drawnPlaces  The shared places the page
     *                                                                        drew; null where it drew none.
     * @return ?ChangeNotificationRequest Null when nothing differs.
     */
    public static function changes(Notification $notification, array $wording, ?array $places, array $drawnWording = [], ?array $drawnPlaces = null): ?ChangeNotificationRequest
    {
        $saved = [];
        foreach ($notification->wording as $channelWording) {
            $channelName = $channelWording->channel instanceof Channel ? $channelWording->channel->value : $channelWording->channel;
            $saved[$channelName] = ['subject' => $channelWording->subject, 'body' => $channelWording->body];
        }
        $sentWording = [];
        foreach ($wording as $channelName => $text) {
            $channel = Channel::tryFrom($channelName);
            if ($channel === null || ($drawnWording[$channelName] ?? $saved[$channelName] ?? null) === $text) {
                continue;
            }
            $sentWording[] = new NotificationWordingInput($channel, $text['subject'], $text['body']);
        }
        $savedPlaces = array_map(static fn (SharedPlace $place): array => ['providerId' => $place->providerId, 'place' => $place->place], $notification->sharedPlaces);
        $placesChanged = $places !== null && $places !== ($drawnPlaces ?? $savedPlaces);
        if ($sentWording === [] && ! $placesChanged) {
            return null;
        }

        return new ChangeNotificationRequest(
            $sentWording === [] ? Omitted::Field : $sentWording,
            $placesChanged ? array_map(static fn (array $place): SharedPlaceInput => new SharedPlaceInput($place['providerId'], $place['place']), $places) : Omitted::Field,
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
        return array_values(self::placeRows($sent));
    }

    /**
     * The shared places the form sent that are not left empty, each by its row of the form.
     *
     * @param  array<array-key, mixed>  $sent  The form's `places`: a list of `providerId` and `place` texts.
     * @return array<int|string, array{providerId: string, place: string}>
     */
    private static function placeRows(array $sent): array
    {
        $places = [];
        foreach ($sent as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $providerId = is_string($row['providerId'] ?? null) ? $row['providerId'] : '';
            $place = is_string($row['place'] ?? null) ? $row['place'] : '';
            if ($providerId !== '' || $place !== '') {
                $places[$index] = ['providerId' => $providerId, 'place' => $place];
            }
        }

        return $places;
    }
}
