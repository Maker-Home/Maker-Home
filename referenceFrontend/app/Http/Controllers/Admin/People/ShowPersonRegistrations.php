<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationSort;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/registrations`: the Registrations tab of one person's page
 * (docs/design.md ADM-2, EVT-7, EVT-8, EVT-21): the classes and other events the person registered for,
 * the newest registration first (listPersonEventRegistrations, sorted by `-createdAt`), ten at a time by
 * the cursor `registrationsCursor`, and under them the person's no-shows and blocks ({@see NoShowHistory}),
 * paged by its own cursor. Each card is read only where the caller may see it (R582); a card the caller
 * may not see is left out whole, and a refused read draws its refusal in its card. Each pager keeps the
 * other's cursor. The acts on a registration are on its event's page, which each row leads to; the acts
 * on a no-show and a block come back here. A person the caller may not see is the API's refusal, as on
 * the Overview.
 */
final readonly class ShowPersonRegistrations
{
    /** The query's name of the registrations' cursor. */
    public const string CURSOR = 'registrationsCursor';

    /** The part of the Registrations card, which its pager redraws. */
    public const string REGISTRATIONS = 'personRegistrations';

    /** The paged parts of the page, which each of its pagers redraws together, so the address describes the screen. */
    public const string PAGED = 'personRegistrations noShowHistory';

    /** The query fields each pager of the page keeps: both cursors. */
    public const array CURSORS = [self::CURSOR, NoShowHistory::CURSOR];

    /** How many registrations a page shows. */
    private const int PAGE = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a card's refusal fit to show.
     * @param  NoShowHistory  $history  The person's no-shows and blocks, for the No-shows card.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the no-shows is told in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private NoShowHistory $history,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the registrations' and the no-shows' cursors in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Registrations');
        }
        $registrations = null;
        if ($this->access->holds(PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView)) {
            $read = $this->api->listPersonEventRegistrations($personId, sort: RegistrationSort::MinusCreatedAt, cursor: FormInput::query($request, self::CURSOR), limit: self::PAGE);
            $registrations = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listPersonEventRegistrations') : $read;
        }

        return new Response($this->views->make('admin.people.registrations', [
            'person' => $person,
            'currentPerson' => $this->access,
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayReset' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
            'mayDecide' => $this->access->holds(PermissionKey::EventsRegistrationBlockDecide),
            'registrations' => $registrations,
            'noShowHistory' => $this->access->holds(PermissionKey::EventsRegistrationBlockView)
                ? $this->history->of($personId, FormInput::query($request, NoShowHistory::CURSOR)) : null,
            'zone' => $this->time->zone(),
        ])->render());
    }
}
