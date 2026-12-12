<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\NotificationTextConsent;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\NotificationChoices;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Portal\NoticeGroups;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/notifications`: how the person is told (docs/design.md NTF-3, POR-9, MSG-9, D94). Their
 * notifications in the groups the server names (`listPersonNotificationPreferences`, read whole and folded by
 * {@see NoticeGroups}), one card for each: the group's one switch for the notifications they may turn off,
 * the ways it goes by, and every notification of it listed with the ways it goes now, whether it must reach
 * them, and Edit; then their consent to texts, with the way to give it or withdraw it
 * (`readPersonTextConsent`). Two calls, and one more for each page past the first, which no catalogue reaches
 * today. A chat direct message is named by the chat service that carries it, from the organization the shell
 * reads. A part the API refuses says so where it would stand. Every press acts in place
 * (public/assets/parts.js): the switch and a box of a group send at once and redraw the groups ({@see self::GROUPS},
 * {@see ChangeNotificationGroup}), Edit, opened in the modal, redraws them too, and Agree to texts, in the
 * modal, and Withdraw redraw the texts' card and the groups ({@see self::TEXTS_AND_GROUPS}).
 */
final readonly class ShowNotifications
{
    /** The page's title. */
    public const string TITLE = 'Notifications';

    /** The name of the form that withdraws the consent to texts, for a refusal shown in its card. */
    public const string TEXT_FORM = 'textConsent';

    /** The part the consent given or withdrawn redraws: the card of texts, with the refusal of Withdraw. */
    public const string TEXTS = 'textConsentCard';

    /** The part that holds every group's card, which a press on a group or a notification's Edit redraws whole. */
    public const string GROUPS = 'noticeGroups';

    /** The parts the consent given or withdrawn redraws: the card of texts, and the groups, whose Text box it opens or closes. */
    public const string TEXTS_AND_GROUPS = self::TEXTS.' '.self::GROUPS;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  NotificationChoices  $choices  Every one of the person's choices.
     * @param  PortalPerson  $person  Whose choices they are.
     * @param  PortalResponses  $responses  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The name of the chat service a direct message goes by.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private NotificationChoices $choices,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $first = $this->choices->ask($token->person->id);
        $consent = $this->pool->readPersonTextConsent($token->person->id)->answer();
        $preferences = $this->choices->every($token->person->id, $first);

        return new Response($this->views->make('portal.notifications.show', [
            'groups' => $preferences instanceof Refusal ? [] : NoticeGroups::fold($preferences),
            'preferencesRefused' => $preferences instanceof Refusal ? $this->refusals->forPerson($preferences, 'listPersonNotificationPreferences') : null,
            'consent' => $consent instanceof Refusal ? null : $consent,
            'consentRefused' => $consent instanceof Refusal ? $this->refusals->forPerson($consent, 'readPersonTextConsent') : null,
            'textable' => $consent instanceof NotificationTextConsent && $consent->mayBeTexted,
            'chat' => $this->organization->organization()?->chatTransportName,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
