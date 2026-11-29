<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeNotificationRequest;
use App\ApiClient\Notification;
use App\ApiClient\NotificationLongVersionInput;
use App\ApiClient\NotificationShortVersionInput;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalError;
use App\ApiClient\SharedPlace;
use App\ApiClient\SharedPlaceInput;
use App\ApiClient\WordingVersion;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\NotificationVersions;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/notifications/{notificationKey}`: the Save of a notification's page, which is its form
 * ({@see ShowNotification}; docs/design.md NTF-1, SLK-5, SLK-9, D201), by `changeNotification`, which asks for a
 * recent reauthentication. The form carries the long version (a subject and a body) and the short version (a
 * body), each where the notification has it, and the shared places, with each as the page drew it
 * (`drawn[...]`). Only what the person changed from that is sent: each version whose subject or body differs,
 * alone, and the shared places when they differ; never what another admin changed since the page was drawn.
 * What the form drew no value for is compared with the notification as it stands, and shared places the form
 * did not show are not sent. With nothing changed nothing is sent. The form's fields of a version are named as
 * the API names them (`longVersion[body]`), so a field the API refuses is marked as it is named; a shared place
 * is named by its place in the list sent (`sharedPlaces.1.place`), so it is renamed to the row of the form it
 * came from (`places.2.place`) before the page marks it. What is sent goes with the notification's version tag
 * the form was drawn with ({@see RecordTags}). A refusal comes back to the page in the server's words, with
 * what was typed and the tag it was sent with, or, for a reauthentication, as its dialog drawn over the page,
 * whose one answer sends the form again whole and whose Cancel puts what was typed back; saved, the page says
 * so. A press of "+ Add channel" or a row's Remove sent with script off saves nothing and draws the page again
 * with one row more or one row less ({@see FormOutcome::rowsChanged()}). Each answer leads back to the page,
 * keeping where it was opened from, as the query carries it or, after the dialog, as the form carries it
 * ({@see OpenedFrom::keptOrSent()}), and acts in place, redrawing its head and its form
 * ({@see ShowNotification::DETAILS}). The route is a POST, not a PATCH, so a Preview pressed in More sends the
 * same form to its own address with no method of the form's own.
 */
final readonly class ChangeNotification
{
    /** The form's name on its page, as its refusal and a press of Add or Remove send it back. */
    public const string FORM = 'notificationText';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  A refused read of the notification.
     * @param  UrlGenerator  $urls  The notification's page.
     * @param  FormOutcome  $outcome  Back to the page, or on to the dialog that confirms it is you.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send what changed.
     *
     * @param  Request  $request  The form, with `longVersion[subject|body]`, `shortVersion[body]`,
     *                            `places[<n>][pluginId|place]` and the same as drawn under
     *                            `drawn[longVersion]`, `drawn[shortVersion]` and `drawn[places]`, with
     *                            `drawn[placeCount]`, which says the places were drawn, none among them.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse|Response
    {
        $notification = $this->api->readNotification($notificationKey);
        if (! $notification instanceof Notification) {
            return $this->answers->unreadable($notification, 'readNotification', 'Notification');
        }
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey, ...OpenedFrom::keptOrSent($request)]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $page);
        if ($rows !== null) {
            return $rows;
        }
        $sentPlaces = FormInput::group($request, 'places');
        $wording = self::wordingSent($request->request->all());
        $places = array_key_exists('places', $request->request->all()) ? self::placesSent($sentPlaces) : null;
        $drawn = FormInput::group($request, 'drawn');
        $body = self::changes(
            $notification,
            $wording,
            $places,
            self::wordingSent($drawn),
            isset($drawn['placeCount']) ? self::placesSent(is_array($drawn['places'] ?? null) ? $drawn['places'] : []) : null,
        );
        if ($body === null) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeNotification', self::FORM, $page);
        }
        $answer = $this->api->changeNotification($notificationKey, $body, $etag);
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, self::fieldsOfTheForm($answer, array_keys(self::placeRows($sentPlaces))), 'changeNotification', self::FORM, $page, ['notificationKey' => $notificationKey]);
        }

        return $this->outcome->done($request, $page, 'The notification was saved.');
    }

    /**
     * The refusal with each shared place it names by its place in the list sent renamed to the row of the
     * form it came from. A version's fields are named in the form as the API names them, and are kept.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<int|string>  $rows  The form's row of each shared place sent, in the order sent.
     */
    public static function fieldsOfTheForm(Refusal $refusal, array $rows): Refusal
    {
        $fields = [];
        foreach ($refusal->error->fields as $field => $message) {
            $field = (string) $field;
            if (preg_match('/^sharedPlaces\.(\d+)\.(.+)$/', $field, $at) === 1 && isset($rows[(int) $at[1]])) {
                $field = 'places.'.$rows[(int) $at[1]].'.'.$at[2];
            }
            $fields[$field] = $message;
        }
        $error = $refusal->error;

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * The operation's body: each version whose wording differs from what the page drew, and the shared
     * places when they differ from what it drew. Where the form drew a version or the places no value,
     * they are compared with the notification as saved.
     *
     * @param  Notification  $notification  The notification as saved.
     * @param  array<string, array{subject: ?string, body: string}>  $wording  The wording sent, by the field of its version.
     * @param  ?list<array{pluginId: string, place: string}>  $places  The shared places sent; null where
     *                                                                 the form showed none.
     * @param  array<string, array{subject: ?string, body: string}>  $drawnWording  The wording the page drew, by the field of its version.
     * @param  ?list<array{pluginId: string, place: string}>  $drawnPlaces  The shared places the page
     *                                                                      drew; null where it drew none.
     * @return ?ChangeNotificationRequest Null when nothing differs.
     */
    public static function changes(Notification $notification, array $wording, ?array $places, array $drawnWording = [], ?array $drawnPlaces = null): ?ChangeNotificationRequest
    {
        $saved = self::savedWording($notification);
        $long = NotificationVersions::field(WordingVersion::Long);
        $short = NotificationVersions::field(WordingVersion::Short);
        $longSent = $wording[$long] ?? null;
        $shortSent = $wording[$short] ?? null;
        $longChanged = $longSent !== null && ($drawnWording[$long] ?? $saved[$long] ?? null) !== $longSent;
        $shortChanged = $shortSent !== null && ($drawnWording[$short] ?? $saved[$short] ?? null) !== $shortSent;
        $savedPlaces = array_map(static fn (SharedPlace $place): array => ['pluginId' => $place->pluginId, 'place' => $place->place], $notification->sharedPlaces);
        $placesChanged = $places !== null && $places !== ($drawnPlaces ?? $savedPlaces);
        if (! $longChanged && ! $shortChanged && ! $placesChanged) {
            return null;
        }

        return new ChangeNotificationRequest(
            $longChanged ? new NotificationLongVersionInput((string) $longSent['subject'], $longSent['body']) : Omitted::Field,
            $shortChanged ? new NotificationShortVersionInput($shortSent['body']) : Omitted::Field,
            $placesChanged ? array_map(static fn (array $place): SharedPlaceInput => new SharedPlaceInput($place['pluginId'], $place['place']), $places) : Omitted::Field,
        );
    }

    /**
     * The wording a form sent, by the field of its version: the long version's subject and body and the
     * short version's body. A long version sent with no subject is sent with an empty one, for the API to
     * say what is missing.
     *
     * @param  array<array-key, mixed>  $sent  The form, or its `drawn` group.
     * @return array<string, array{subject: ?string, body: string}>
     */
    public static function wordingSent(array $sent): array
    {
        $wording = [];
        foreach (WordingVersion::cases() as $version) {
            $field = NotificationVersions::field($version);
            $text = $sent[$field] ?? null;
            if (! is_array($text) || ! is_string($text['body'] ?? null)) {
                continue;
            }
            $subject = $text['subject'] ?? null;
            $wording[$field] = ['subject' => $version === WordingVersion::Long ? (is_string($subject) ? $subject : '') : null, 'body' => $text['body']];
        }

        return $wording;
    }

    /**
     * The wording typed, as the form is filled in again: each field of each version by its name.
     *
     * @param  array<string, array{subject: ?string, body: string}>  $wording  The wording sent, by the field of its version.
     * @return array<string, array<string, string>>
     */
    public static function typed(array $wording): array
    {
        return array_map(static fn (array $text): array => array_filter($text, is_string(...)), $wording);
    }

    /**
     * The notification's wording as saved, by the field of its version, as the form sends it.
     *
     * @param  Notification  $notification  The notification.
     * @return array<string, array{subject: ?string, body: string}>
     */
    private static function savedWording(Notification $notification): array
    {
        $saved = [];
        if ($notification->longVersion !== null) {
            $saved[NotificationVersions::field(WordingVersion::Long)] = ['subject' => $notification->longVersion->subject, 'body' => $notification->longVersion->body];
        }
        if ($notification->shortVersion !== null) {
            $saved[NotificationVersions::field(WordingVersion::Short)] = ['subject' => null, 'body' => $notification->shortVersion->body];
        }

        return $saved;
    }

    /**
     * The shared places the form sent, in order: a row left empty is left out, a row half filled is sent
     * as it is, for the API to say what is missing.
     *
     * @param  array<array-key, mixed>  $sent  The form's `places`: a list of `pluginId` and `place` texts.
     * @return list<array{pluginId: string, place: string}>
     */
    public static function placesSent(array $sent): array
    {
        return array_values(self::placeRows($sent));
    }

    /**
     * The shared places the form sent that are not left empty, each by its row of the form.
     *
     * @param  array<array-key, mixed>  $sent  The form's `places`: a list of `pluginId` and `place` texts.
     * @return array<int|string, array{pluginId: string, place: string}>
     */
    private static function placeRows(array $sent): array
    {
        $places = [];
        foreach ($sent as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $pluginId = is_string($row['pluginId'] ?? null) ? $row['pluginId'] : '';
            $place = is_string($row['place'] ?? null) ? $row['place'] : '';
            if ($pluginId !== '' || $place !== '') {
                $places[$index] = ['pluginId' => $pluginId, 'place' => $place];
            }
        }

        return $places;
    }
}
