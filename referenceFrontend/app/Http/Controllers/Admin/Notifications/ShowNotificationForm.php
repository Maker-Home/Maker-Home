<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Notification;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/notifications/{notificationKey}/edit`: the one form that changes a notification's text and
 * its shared places (docs/design.md NTF-1, SLK-5, D201), by `readNotification`, a form's own page that
 * Edit on the notification's page ({@see ShowNotification}) opens in a modal. It is drawn again after a
 * refusal of its save ({@see ChangeNotification}), after a press of Add or Remove with script off, and
 * after a Preview ({@see PreviewNotification}), with what was typed and the preview under it. A shared
 * place's transport is chosen by name where the person may list plugins
 * ({@see ShowNotification::transports()}), and typed by its id otherwise.
 */
final readonly class ShowNotificationForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  The last preview.
     * @param  CurrentPerson  $permissions  Which acts the form offers.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with the refusal the last save or preview left.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): View|Response|RedirectResponse
    {
        $notification = $this->api->readNotification($notificationKey);
        if (! $notification instanceof Notification) {
            return $this->answers->unreadable($notification, 'readNotification', 'Edit the text');
        }
        $showPlaces = ShowNotification::showsPlaces($notification);

        return $this->views->make('admin.notifications.edit', [
            'notification' => $notification,
            'showPlaces' => $showPlaces,
            'transports' => $showPlaces ? ShowNotification::transports($this->api, $this->permissions) : null,
            'mayChange' => $this->permissions->mayCall('changeNotification'),
            'mayWriteText' => $this->permissions->mayCall('changeNotification') || $this->permissions->mayCall('previewNotification'),
            'preview' => $this->feedback->kept(ShowNotification::PREVIEW),
            'refusal' => FormFaults::fromSession($request->session())->pageRefusal(),
        ]);
    }
}
