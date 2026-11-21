<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events`: every event, drafts and private ones among them, by its first meeting, a page at
 * a time (listEvents, docs/design.md ADM-1, W-39, W-54), drawn from what the list declares
 * ({@see EventList}): its address is read by the list's reader, which keeps what the operation allows and
 * drops the rest, and the API is asked with that, paged by its cursor. Over the list stands the list's bar
 * ({@see ListBars}): Views, with the built-in views and the saved views of the report `managedEventList`;
 * then the bar's one form, with Status, Category and Meets, Add filter and Apply; then Clear all. Export
 * of the report stands in the page's header. The admin's home opens
 * it for today's classes with Meets set to today. An address the reader had to mend is answered with a
 * redirect to the address as mended before anything is read for the bar. Each row's link carries the
 * list's address, so the event's page steps through it. Each event shows its state as the API answers it,
 * when it first meets, where, who it is for, how a person comes and, for an event of a run, the day its
 * run ends. New event and Book an area are offered where the API says the person may manage events; Book
 * an area is the same form opened with private chosen. A refusal of the list is the refused page.
 */
final readonly class ListEvents
{
    /**
     * @param  EventList  $events  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private EventList $events,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, 'Events');
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(EventList::ROUTE);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $events = $this->events->page($query);
        if ($events instanceof Refusal) {
            return $this->answers->refusedPage($events, 'listEvents', 'Events');
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.events.index', [
            'events' => $events,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'mayManage' => $this->person->holds(PermissionKey::EventsEventManage),
        ])->render());
    }
}
