<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Channel;
use App\ApiClient\CurrentToken;
use App\ApiClient\NotificationPreference;
use App\ApiClient\NotificationTextConsent;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\NotificationChoices;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\NoticeWords;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/notifications/{notificationKey}/edit`: the form that chooses the channels one type of
 * notice goes on (docs/design.md NTF-3, MSG-9, D94), a form's own page, which the Notifications page opens
 * in a modal over itself. A box for each channel the notice may go on, in its own order, ticked for the
 * ones chosen. A notice that must reach the person keeps at least one: where one channel alone is
 * chosen, its box is ticked and cannot be cleared, and the form says why. Text is offered only to a person
 * whose consent to texts stands at their confirmed number (`readPersonTextConsent`, asked only where text
 * is one of the notice's channels); the API holds both rules again. The form carries the version tag of the
 * choice as the list of the person's choices gave it ({@see RecordTags}).
 *
 * The API reads no one notice, so the form finds it in the person's list (`listPersonNotificationPreferences`,
 * {@see NotificationChoices}): one call for every notice there is today. A notice the list does not hold is not
 * found. A chat direct message is named by the chat service that carries it, from the organization the shell reads.
 */
final readonly class ShowNotificationForm
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  NotificationChoices  $choices  Every one of the person's choices.
     * @param  OrganizationTime  $organization  The name of the chat service a direct message goes by.
     * @param  PortalPerson  $person  Whose choice it is.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The Notifications page and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private NotificationChoices $choices,
        private OrganizationTime $organization,
        private PortalPerson $person,
        private PortalResponses $responses,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowNotifications::TITLE);
        }
        $preference = $this->find($token->person->id, $notificationKey);
        if (! $preference instanceof NotificationPreference) {
            return $this->responses->refusedPage($preference, 'listPersonNotificationPreferences', ShowNotifications::TITLE);
        }
        $consent = in_array(Channel::Text, $preference->channels, true) ? $this->pool->readPersonTextConsent($token->person->id)->answer() : null;

        return new Response($this->views->make('portal.notifications.edit', [
            'preference' => $preference,
            'name' => NoticeWords::name($preference->notificationKey),
            'chat' => $this->organization->organization()?->chatTransportName,
            'textable' => $consent instanceof NotificationTextConsent && $consent->mayBeTexted,
            'locked' => self::locked($preference),
            'action' => $this->urls->route('portal.notifications.change', ['notificationKey' => $notificationKey]),
            'back' => $this->urls->route('portal.notifications'),
            'faults' => FormFaults::fromSession($this->session),
            'etag' => RecordTags::forForm($request, ChangeNotification::FORM, $preference->etag),
        ])->render());
    }

    /**
     * The channel whose box cannot be cleared: the one channel chosen for a notice that must reach the
     * person; null where any box may be cleared.
     *
     * @param  NotificationPreference  $preference  The person's choice for the notice.
     */
    public static function locked(NotificationPreference $preference): ?string
    {
        if ($preference->canBeTurnedOff || count($preference->chosenChannels) !== 1) {
            return null;
        }

        return NoticeWords::value($preference->chosenChannels[0]);
    }

    /**
     * The person's choice for one notice, from their list.
     *
     * @param  string  $personId  The person.
     * @param  string  $notificationKey  The notice's key.
     * @return NotificationPreference|Refusal The list's refusal; `notFound` where the list does not hold it.
     */
    private function find(string $personId, string $notificationKey): NotificationPreference|Refusal
    {
        $choices = $this->choices->every($personId, $this->choices->ask($personId));
        if ($choices instanceof Refusal) {
            return $choices;
        }
        foreach ($choices as $preference) {
            if ($preference->notificationKey === $notificationKey) {
                return $preference;
            }
        }

        return ChoicesRefusals::noSuchNotice();
    }
}
