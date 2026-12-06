<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/notifications`: how the person is told (docs/design.md NTF-3, POR-9, MSG-9, D94). For each
 * type of notice, the channels it goes on now, in the order they are tried, or that it is off, whether it
 * must reach them, and a link to change it (`listPersonNotificationPreferences`, one page of them, with a
 * link to the next); and their consent to texts, with the way to give it or withdraw it
 * (`readPersonTextConsent`). Two calls. A part the API refuses says so where it would stand. Every press
 * acts in place (public/assets/parts.js): Edit, opened in the modal, redraws the notifications
 * ({@see self::CHOICES}), and Agree to texts, in the modal, and Withdraw redraw the texts' card
 * ({@see self::TEXTS}).
 */
final readonly class ShowNotifications
{
    /** The page's title. */
    public const string TITLE = 'Notifications';

    /** The name of the form that withdraws the consent to texts, for a refusal shown in its card. */
    public const string TEXT_FORM = 'textConsent';

    /** The part a choice saved redraws: the card of notifications, with how each reaches the person. */
    public const string CHOICES = 'noticeChoices';

    /** The part the consent given or withdrawn redraws: the card of texts, with the refusal of Withdraw. */
    public const string TEXTS = 'textConsentCard';

    /** How many notices one page lists. */
    public const int PAGE_SIZE = 100;

    /** The query's field that carries the cursor of the next page. */
    public const string CURSOR_FIELD = 'cursor';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose choices they are.
     * @param  PortalAnswers  $answers  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose query may carry the cursor of the next page.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $cursor = FormInput::query($request, self::CURSOR_FIELD);
        $preferences = $this->pool->listPersonNotificationPreferences($token->person->id, $cursor !== null && $cursor !== '' ? $cursor : null, self::PAGE_SIZE, returnTotalSize: true)->answer();
        $consent = $this->pool->readPersonTextConsent($token->person->id)->answer();

        return new Response($this->views->make('portal.notifications.show', [
            'preferences' => $preferences instanceof Refusal ? [] : $preferences->items,
            'nextCursor' => $preferences instanceof Refusal ? null : $preferences->nextCursor,
            'preferencePage' => $preferences instanceof Refusal ? null : $preferences,
            'preferencesRefused' => $preferences instanceof Refusal ? $this->refusals->forPerson($preferences, 'listPersonNotificationPreferences') : null,
            'consent' => $consent instanceof Refusal ? null : $consent,
            'consentRefused' => $consent instanceof Refusal ? $this->refusals->forPerson($consent, 'readPersonTextConsent') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
