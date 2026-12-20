<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Audience;
use App\ApiClient\Capability;
use App\ApiClient\Notification;
use App\ApiClient\NotificationGroup;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\Setting;
use App\ApiClient\WordingVersion;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\NotificationGroupSwitch;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/notifications/{notificationKey}`: one notification of the catalogue, a page that is its form
 * (docs/design.md NTF-1, SLK-5, D201, ADM-1, D317), by `readNotification`, under its head. Opened from the
 * catalogue, whose address its link carries ({@see NotificationList}), it steps through it
 * (readNotificationNeighbors); opened from another page of the admin screens, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to Notifications.
 *
 * Its first sections hold the form the head's Save sends ({@see ChangeNotification}): its long and its short
 * version, each where the notification has it, with the channels that carry it said in words, and its chat
 * channels where it is told to one or has some. A channel carries one version as a fact of the channel, so the
 * page never asks which. After the form stands what it is, as text: what triggers it, who is told, its channels
 * and timing, whether people can turn it off, and its key. A destination's transport is chosen or named from
 * the message transports, by `listPlugins`, where the person may list plugins ({@see self::transports()}).
 *
 * More holds Preview of each version, which sends the version's text as it stands in the form, saved or not,
 * and draws what would be sent in a section after the form ({@see PreviewNotification}), and a test of each
 * version, sent to the person alone with the saved text ({@see SendNotificationTest}). Each test carries an
 * idempotency key of its own ({@see IdempotencyKeys}): a new one each time the head is drawn, but after a test of
 * that version whose outcome is not known, the one that was sent, so a test sent twice is sent once (API-4).
 * Save, each Preview and each test are drawn disabled with the kit's words where the API says the person may not
 * make its call, and the fields where they may neither change nor preview the text.
 *
 * Under its name the head says that nothing in its group is sent to anyone while the group is off for the
 * organization (NTF-1, MIG-42), read by `readSetting` where the person may read settings
 * ({@see NotificationGroupSwitch}), but for a notification sent whatever its group says.
 */
final readonly class ShowNotification
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'notificationForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'notificationHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'notificationDetails';

    /** The parts Save and Discard redraw: the head and the part that holds the form. */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** The parts a Preview redraws: the head, whose links name the preview's section, and the preview. */
    public const string PREVIEW_PARTS = self::HEAD.' notificationPreview';

    /** The part a test redraws: the head, whose More draws each test with its key. */
    public const string TEST = self::HEAD;

    /** The name a preview is kept under for the page ({@see PreviewNotification}). */
    public const string PREVIEW = 'notificationPreview';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Notifications';

    /** The most message transports offered: more than any installation has. */
    private const int MOST_TRANSPORTS = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  AdminFeedback  $feedback  The last preview.
     * @param  CurrentPerson  $permissions  Which controls work.
     * @param  IdempotencyKeys  $keys  The tests' idempotency keys.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The catalogue, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
        private IdempotencyKeys $keys,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last press left.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->permissions->token();
        $notification = $this->pool->readNotification($notificationKey)->answer();
        if (! $notification instanceof Notification) {
            return $this->responses->unreadable($notification, 'readNotification', self::BACK_TO);
        }
        $showDestinations = self::showsDestinations($notification);
        $mayChange = $this->permissions->mayCall('changeNotification');

        return new Response($this->views->make('admin.notifications.show', [
            'notification' => $notification,
            'showDestinations' => $showDestinations,
            'transports' => $showDestinations ? self::transports($this->api, $this->permissions) : null,
            'textOpen' => $mayChange || $this->permissions->mayCall('previewNotification'),
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'faults' => FormFaults::fromSession($request->session()),
            'sentBack' => $request->session()->get(AdminFeedback::SENT_BACK) === ChangeNotification::FORM,
            'etag' => RecordTags::forForm($request, ChangeNotification::FORM, $notification->etag),
            'preview' => $this->feedback->kept(self::PREVIEW),
            'testKeys' => array_combine(
                array_map(static fn (WordingVersion $version): string => $version->value, WordingVersion::cases()),
                array_map(fn (WordingVersion $version): string => $this->keys->forForm($request, SendNotificationTest::formOf($version)), WordingVersion::cases()),
            ),
            // The neighbors are read once the notification is given, and only where the catalogue opened it.
            'steps' => $this->stepping->steps($request, NotificationList::ROUTE, NotificationList::OPERATION, $notification->key, 'admin.notifications.show', 'notificationKey')
                ?? OpenedFrom::backAlone($request, $this->urls->route(NotificationList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
            'groupOff' => $this->groupOff($notification),
        ])->render());
    }

    /**
     * Whether the notification is held because its group is off for the organization, as its switch reads;
     * false for one sent whatever its group says, a post to a destination among them, and where the person
     * may not read the switch or its read is refused.
     *
     * @param  Notification  $notification  The notification.
     */
    private function groupOff(Notification $notification): bool
    {
        if (! $notification->group instanceof NotificationGroup || $notification->alwaysSent === true || ! $this->permissions->mayCall('readSetting')) {
            return false;
        }
        $switch = $this->api->readSetting(NotificationGroupSwitch::settingKey($notification->group));

        return $switch instanceof Setting && $switch->value !== true;
    }

    /**
     * Whether the notification's destinations are shown: where it is told to a place, or has places.
     *
     * @param  Notification  $notification  The notification.
     */
    public static function showsDestinations(Notification $notification): bool
    {
        return $notification->audience === Audience::Channel || $notification->destinations !== [];
    }

    /**
     * The message transports a destination is named or chosen by, where the person may list plugins;
     * null where they may not or the list is refused, and a place's plugin is then typed by its id.
     *
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $permissions  Whether the person may list plugins.
     * @return ?list<Plugin>
     */
    public static function transports(ApiClient $api, CurrentPerson $permissions): ?array
    {
        if (! $permissions->mayCall('listPlugins')) {
            return null;
        }
        $transports = $api->listPlugins(Capability::MessageTransportInterface, null, null, self::MOST_TRANSPORTS);

        return $transports instanceof PluginList ? $transports->items : null;
    }
}
