<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Audience;
use App\ApiClient\Capability;
use App\ApiClient\Notification;
use App\ApiClient\PermissionKey;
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
 * fact of the channel, so the page never asks which. The page draws the form that changes either version
 * and the shared places it is posted to, a preview of each version with the wording in the form, saved or
 * not, and a test of each version sent to the person alone: each disabled where the API says the person
 * may not manage notifications. Each version's test form carries an idempotency key of its own ({@see IdempotencyKeys}): a
 * new one each time the page is drawn, but after a test of that version whose outcome is not known,
 * where it is the one that was sent, so a test sent twice is sent once (API-4). A shared place's
 * transport is chosen by name from the message transports, by `listPlugins`, where the person may list
 * plugins; otherwise it is typed by its id.
 *
 * Each press acts in place (public/assets/parts.js): a test redraws the test's card ({@see self::TEST}),
 * with a refusal of it there; Save and each Preview redraw the text's card and the preview
 * ({@see self::WORDING}), with a refusal of them in the text's card, and a preview shown scrolls into view.
 */
final readonly class ShowNotification
{
    /** The name a preview is kept under for the page ({@see PreviewNotification}). */
    public const string PREVIEW = 'notificationPreview';

    /** The part a test redraws: the card that sends it. */
    public const string TEST = 'notificationTest';

    /** The parts Save and each Preview redraw: the text's card, with its form, and the preview under it. */
    public const string WORDING = 'notificationWording notificationPreview';

    /** The most message transports offered: more than any installation has. */
    private const int MOST_TRANSPORTS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said, and the last preview.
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

        $showPlaces = $notification->audience === Audience::Channel || $notification->sharedPlaces !== [];
        $transports = $showPlaces && $this->permissions->holds(PermissionKey::SystemPluginView)
            ? $this->api->listPlugins(Capability::MessageTransportInterface, null, null, self::MOST_TRANSPORTS)
            : null;

        $faults = FormFaults::fromSession($request->session());

        return $this->views->make('admin.notifications.show', [
            'notification' => $notification,
            'showPlaces' => $showPlaces,
            'transports' => $transports instanceof PluginList ? $transports->items : null,
            'mayManage' => $this->permissions->holds(PermissionKey::MessagesNotificationManage),
            'testKeys' => array_combine(
                array_map(static fn (WordingVersion $version): string => $version->value, WordingVersion::cases()),
                array_map(fn (WordingVersion $version): string => $this->keys->forForm($request, SendNotificationTest::formOf($version)), WordingVersion::cases()),
            ),
            'preview' => $this->feedback->kept(self::PREVIEW),
            'refusal' => $faults->pageRefusal(),
            'testRefusal' => $faults->refusalFor(SendNotificationTest::formOf(WordingVersion::Long)) ?? $faults->refusalFor(SendNotificationTest::formOf(WordingVersion::Short)),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
