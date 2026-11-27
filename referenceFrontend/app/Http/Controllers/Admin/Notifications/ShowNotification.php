<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Audience;
use App\ApiClient\Capability;
use App\ApiClient\Notification;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\WordingVersion;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One notification of the catalogue (docs/design.md NTF-1, SLK-5, D201), by `readNotification`: what
 * triggers it, who is told, its channels and timing, and its long and its short version, each where the
 * notification has it, with the channels that carry it said in words. A channel carries one version as a
 * fact of the channel, so the page never asks which. The page draws the text and the shared places it is
 * posted to read-only, with Edit, which opens the form that changes them ({@see ShowNotificationForm}),
 * and a test of each version sent to the person alone: each disabled where the API says the person may
 * not make its call. Each version's test form carries an idempotency key of its own ({@see IdempotencyKeys}): a
 * new one each time the page is drawn, but after a test of that version whose outcome is not known,
 * where it is the one that was sent, so a test sent twice is sent once (API-4). A shared place's
 * transport is named from the message transports, by `listPlugins`, where the person may list plugins
 * ({@see self::transports()}).
 *
 * Each press acts in place (public/assets/parts.js): a test redraws the test's card ({@see self::TEST}),
 * with a refusal of it there; the form's save redraws the text's card ({@see self::WORDING}).
 */
final readonly class ShowNotification
{
    /** The name a preview is kept under for the form's page ({@see PreviewNotification}). */
    public const string PREVIEW = 'notificationPreview';

    /** The part a test redraws: the card that sends it. */
    public const string TEST = 'notificationTest';

    /** The part the form's save redraws: the text's card. */
    public const string WORDING = 'notificationWording';

    /** The most message transports offered: more than any installation has. */
    private const int MOST_TRANSPORTS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  CurrentPerson  $permissions  Which forms to offer.
     * @param  IdempotencyKeys  $keys  The tests' idempotency keys.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last test's sending left.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): View|Response|RedirectResponse
    {
        $notification = $this->api->readNotification($notificationKey);
        if (! $notification instanceof Notification) {
            return $this->answers->unreadable($notification, 'readNotification', 'Notification');
        }

        $showPlaces = self::showsPlaces($notification);
        $faults = FormFaults::fromSession($request->session());

        return $this->views->make('admin.notifications.show', [
            'notification' => $notification,
            'showPlaces' => $showPlaces,
            'transports' => $showPlaces ? self::transports($this->api, $this->permissions) : null,
            'testKeys' => array_combine(
                array_map(static fn (WordingVersion $version): string => $version->value, WordingVersion::cases()),
                array_map(fn (WordingVersion $version): string => $this->keys->forForm($request, SendNotificationTest::formOf($version)), WordingVersion::cases()),
            ),
            'testRefusal' => $faults->refusalFor(SendNotificationTest::formOf(WordingVersion::Long)) ?? $faults->refusalFor(SendNotificationTest::formOf(WordingVersion::Short)),
            'notice' => $this->feedback->notice(),
        ]);
    }

    /**
     * Whether the notification's shared places are shown: where it is told to a place, or has places.
     *
     * @param  Notification  $notification  The notification.
     */
    public static function showsPlaces(Notification $notification): bool
    {
        return $notification->audience === Audience::Channel || $notification->sharedPlaces !== [];
    }

    /**
     * The message transports a shared place is named or chosen by, where the person may list plugins;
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
