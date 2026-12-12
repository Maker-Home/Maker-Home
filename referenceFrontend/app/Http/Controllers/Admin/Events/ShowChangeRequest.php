<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventChangeRequest;
use App\ApiClient\EventChangeRequestMeeting;
use App\ApiClient\Refusal;
use App\ApiClient\TaskListKey;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Http\Controllers\Admin\TaskLists\TasksList;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\TaskListWords;
use App\Support\Events\MeetingChoice;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/changeRequests/{eventChangeRequestId}`: an instructor's request to move or
 * cancel a class (docs/design.md EVT-11, QUE-3, ADM-1), read by itself (`readEventChangeRequest`) beside
 * the class as `readEvent` answers it, both in one round. It has no field of its own, so it stands under the
 * record head with no Save: the way back and stepping, its status, and its one main act, Approve
 * ({@see ApproveChangeRequest}), where Save would stand, with Approve anyway after a double booking, and
 * Decline in More, which opens its form ({@see ShowDeclineChangeRequest}), each drawn disabled for an admin
 * who may not make its call. Its one section holds the class by its title, linked to its page; who asked;
 * what is asked, a move as its meetings and its area as they stand and as asked, side by side, a cancel in
 * words; the reason; and the day. A request decided or withdrawn says how it stands, by whom and when, with
 * the admin's words where it was declined, and offers nothing.
 *
 * Opened from the class's page, whose address its link carries as the list's ({@see EventChangeRequestList}),
 * it steps through the class's requests, read once the request is given (readEventChangeRequestNeighbors),
 * and Back leads to the class's page as it was, its own stepping kept. Opened from a task list, whose address its
 * link carries, Back alone leads to the task list by its name; opened any other way, Back alone leads to the
 * class by its title. Approve and Decline keep the address, so the page they come back to still steps.
 */
final readonly class ShowChangeRequest
{
    /** The page's title. */
    public const string TITLE = 'Request from an instructor';

    /** The parts Approve and Decline's save redraw (public/assets/parts.js): the head with its actions, and everything under it, since a decided request offers nothing more. */
    public const string WHOLE = 'requestHead requestBody';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key Approve carries.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the class's requests.
     * @param  ListRegistry  $lists  The task list an address names, for Back alone.
     * @param  UrlGenerator  $urls  The class's page, for Back alone.
     * @param  OrganizationTime  $time  The organization's zone, which the areas' times are said in.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private IdempotencyKeys $keys,
        private Factory $views,
        private Stepping $stepping,
        private ListRegistry $lists,
        private UrlGenerator $urls,
        private OrganizationTime $time,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $eventChangeRequestId  The request, from the path.
     *
     * @throws NotFoundHttpException For a request of another class.
     */
    public function __invoke(Request $request, string $eventId, string $eventChangeRequestId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readEventNeighbors', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $eventAsked = $this->pool->readEvent($eventId);
        $requestAsked = $this->pool->readEventChangeRequest($eventChangeRequestId);
        $this->pool->send();
        $managed = $eventAsked->answer();
        if ($managed instanceof Refusal) {
            return $this->responses->refusedPage($managed, 'readEvent', self::TITLE);
        }
        $asked = $requestAsked->answer();
        if ($asked instanceof Refusal) {
            return $this->responses->refusedPage($asked, 'readEventChangeRequest', self::TITLE);
        }
        if ($asked->event->id !== $eventId) {
            throw new NotFoundHttpException('The class has no such request.');
        }
        // The neighbors are read once the request is given, and only where its class's page opened it.
        $steps = $this->stepping->ask($request, EventChangeRequestList::ROUTE, EventChangeRequestList::OPERATION, $eventChangeRequestId, 'admin.events.changeRequests.show', 'eventChangeRequestId', ['eventId' => $eventId]);
        if ($steps !== null) {
            $this->pool->send();
        }

        return new Response($this->views->make('admin.events.changeRequest', [
            'event' => $managed,
            'asked' => $asked,
            'rows' => self::rows($managed, $asked, $this->time->zone()),
            'steps' => $this->stepping->drawn($steps) ?? $this->backAlone($request, $managed),
            'fromList' => ChangeCourse::listOf($request),
            'approveKey' => $this->keys->forForm($request, ApproveChangeRequest::FORM),
        ])->render());
    }

    /**
     * Back alone: to the task list the page was opened from, by its name, where its address names one; to the
     * class, by its title, otherwise.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  CalendarEvent  $event  The class.
     */
    private function backAlone(Request $request, CalendarEvent $event): Steps
    {
        $from = $this->lists->at(FormInput::query($request, ListAddress::FIELD), TasksList::ROUTE, TasksList::OPERATION);
        $taskList = $from !== null ? TaskListKey::tryFrom($from->routeParameters[TasksList::TASK_LIST] ?? '') : null;

        return $taskList !== null
            ? Steps::backAlone($from->url, TaskListWords::title($taskList, 2))
            : Steps::backAlone($this->urls->route('admin.events.show', ['eventId' => $event->id]), $event->title);
    }

    /**
     * A move side by side: each meeting as it stands and as asked, then its areas, and the new ones asked
     * with theirs (EVT-25). Each row is its heading, then a start and an end, or words; there are none for a
     * cancel.
     *
     * @param  CalendarEvent  $event  The class as it stands.
     * @param  EventChangeRequest  $asked  The request.
     * @param  \DateTimeZone  $zone  The organization's zone.
     * @return list<array{label: string, now: string|list<?\DateTimeImmutable>|null, asked: string|list<?\DateTimeImmutable>}>
     */
    private static function rows(CalendarEvent $event, EventChangeRequest $asked, \DateTimeZone $zone): array
    {
        $move = $asked->move;
        if ($move === null) {
            return [];
        }
        $byId = [];
        foreach ($move->meetings as $meeting) {
            if ($meeting->meetingId !== null) {
                $byId[$meeting->meetingId] = $meeting;
            }
        }
        $rows = [];
        $standing = [];
        foreach (MeetingChoice::ordered($event->meetings) as $index => $meeting) {
            $standing[] = $meeting->id;
            $to = $byId[$meeting->id] ?? null;
            $rows[] = [
                'label' => 'Meeting '.($index + 1),
                'now' => self::times($meeting),
                'asked' => $to === null ? 'Removed' : self::asked($to),
            ];
            $rows[] = [
                'label' => 'Its areas',
                'now' => EventWords::meetingAreas($meeting, $zone),
                'asked' => $to === null ? 'Removed' : EventWords::areas($to->areas, $zone),
            ];
        }
        foreach ($move->meetings as $meeting) {
            if ($meeting->meetingId === null || ! in_array($meeting->meetingId, $standing, true)) {
                $rows[] = ['label' => 'New meeting', 'now' => null, 'asked' => self::asked($meeting)];
                $rows[] = ['label' => 'Its areas', 'now' => null, 'asked' => EventWords::areas($meeting->areas, $zone)];
            }
        }

        return $rows;
    }

    /**
     * A meeting as it stands, as its start and its end.
     *
     * @param  CalendarMeeting  $meeting  The meeting.
     * @return list<?\DateTimeImmutable>
     */
    private static function times(CalendarMeeting $meeting): array
    {
        return [$meeting->startsAt, $meeting->endsAt];
    }

    /**
     * A meeting as asked, as its start and its end, where the request states one.
     *
     * @param  EventChangeRequestMeeting  $meeting  The meeting.
     * @return list<?\DateTimeImmutable>
     */
    private static function asked(EventChangeRequestMeeting $meeting): array
    {
        return [$meeting->startsAt, $meeting->endsAt];
    }
}
