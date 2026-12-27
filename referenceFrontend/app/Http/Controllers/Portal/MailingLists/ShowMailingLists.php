<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/lists`: the mailing lists the person may join or leave, and which they are on
 * (MSG-3, MSG-5, POR-9, `listPersonMailingListSubscriptions`), one call, a page that holds every list. Each list with what it is
 * for, whether they get it, and one button that joins it or leaves it; a list the old member system still
 * keeps is shown and not offered to change. With no email address known to be theirs nothing is sent to
 * them and no list is shown, and the page says where to set one. Join and Leave act in place
 * (public/assets/parts.js), redrawing the card of lists ({@see self::LISTS}), with a refusal inside it.
 */
final readonly class ShowMailingLists
{
    /** The most lists one page holds: as many as there can be, so the page draws them all. */
    public const int MOST_LISTS = 200;

    /** The page's title. */
    public const string TITLE = 'Mailing lists';

    /** The name of the forms that join or leave a list, for a refusal shown above the list. */
    public const string FORM = 'mailingList';

    /** The part Join and Leave redraw: the card of lists, with the refusal of a press over them. */
    public const string LISTS = 'yourLists';

    /**
     * @param  PortalPerson  $person  Whose lists they are.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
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
        $subscriptions = $this->api->listPersonMailingListSubscriptions($token->person->id, limit: self::MOST_LISTS);

        return new Response($this->views->make('portal.lists.show', [
            'subscriptions' => $subscriptions instanceof Refusal ? null : $subscriptions,
            'refused' => $subscriptions instanceof Refusal ? $this->refusals->forPerson($subscriptions, 'listPersonMailingListSubscriptions') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
