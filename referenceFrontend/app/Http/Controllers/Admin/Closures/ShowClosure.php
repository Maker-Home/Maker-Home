<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiPool;
use App\ApiClient\ClosureState;
use App\ApiClient\Refusal;
use App\ApiClient\SessionState;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Closures\ClosurePermission;
use App\Services\Admin\Closures\PeriodSessions;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures/{closureId}`: one closure, a record's page with no field of its own under the record
 * head, with the sessions of its period as they now stand and, while it is not lifted, Lift the closure
 * where Save would stand (EVT-27, ADM-1).
 *
 * Each link to an announcement is drawn disabled where the person may not read announcements, and Lift the
 * closure where the person may not lift it. Opened from the list of closures, it steps through the list.
 * Opened from another page of the admin screens, Back alone leads there, its address kept; opened any other
 * way, Back alone leads to Closures.
 */
final readonly class ShowClosure
{
    /** The page's title where the closure cannot be read. */
    public const string TITLE = 'Closure';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  PeriodSessions  $periodEvents  The sessions of its period.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  Makes the sessions' refusal fit to show.
     * @param  ClosurePermission  $permission  Whether the person may lift it.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PeriodSessions $periodEvents,
        private AdminResponses $responses,
        private RefusalsForPeople $refusals,
        private ClosurePermission $permission,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $closure = $this->pool->readClosure($closureId)->answer();
        if ($closure instanceof Refusal) {
            return $this->responses->refusedPage($closure, 'readClosure', self::TITLE);
        }
        $unlisted = $this->responses->unlessRoleRefusal('readSessionNeighbors');
        $sessions = $unlisted ?? $this->periodEvents->between($closure->startsAt, $closure->endsAt, [SessionState::Published, SessionState::Canceled]);

        return new Response($this->views->make('admin.closures.show', [
            'closure' => $closure,
            'sessions' => is_array($sessions) ? $sessions : [],
            'eventsRefusal' => match (true) {
                $sessions instanceof ShownRefusal => $sessions,
                $sessions instanceof Refusal => $this->refusals->forPerson($sessions, 'listSessions'),
                default => null,
            },
            'liftable' => $closure->state !== ClosureState::Lifted,
            'liftRefused' => $this->permission->refused('liftClosure'),
            // The neighbors are read once the closure is given, and only where the list of closures opened it.
            'steps' => $this->stepping->steps($request, ClosureList::ROUTE, ClosureList::OPERATION, $closureId, 'admin.closures.show', 'closureId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(ClosureList::ROUTE), ListClosures::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
