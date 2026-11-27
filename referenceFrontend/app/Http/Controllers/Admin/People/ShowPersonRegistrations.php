<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Relationships;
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
 *
 * The tab asks for its reads at once where they do not depend on each other (docs/codingStandards.md,
 * Pages): the read of who is calling first, alone; then the person with the organization
 * ({@see PersonPageRecord}); then the cards' reads together ({@see PersonRegistrationsReader}).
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
    public const int PAGE = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PersonPageRecord  $record  The person, read in the tab's first round.
     * @param  PersonRegistrationsReader  $reader  The reads of the tab's cards.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the no-shows is told in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PersonPageRecord $record,
        private PersonRegistrationsReader $reader,
        private CurrentPerson $access,
        private AdminAnswers $pages,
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
        // Who is calling, alone and first: every read after it needs it.
        $this->access->token();
        $this->record->open($personId);
        $this->record->ask();
        $this->time->ask();
        $this->pool->send();
        $person = $this->record->person();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Registrations');
        }
        $this->reader->open($request);
        $this->reader->ask();
        $this->pool->send();

        return new Response($this->views->make('admin.people.registrations', [
            'person' => $person,
            'currentPerson' => $this->access,
            'relationships' => Relationships::toPerson($person, $this->access),
            'mayDecide' => $this->access->mayCall('excuseNoShow'),
            ...$this->reader->shown(),
            'zone' => $this->time->zone(),
        ])->render());
    }
}
