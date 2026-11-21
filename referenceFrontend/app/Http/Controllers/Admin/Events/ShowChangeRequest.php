<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventChangeRequest;
use App\ApiClient\EventChangeRequestMeeting;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\MeetingChoice;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/changeRequests/{eventChangeRequestId}`: an instructor's request to move or
 * cancel a class (docs/design.md EVT-11, QUE-3), read by itself (`readEventChangeRequest`) beside the
 * class as `readEvent` answers it. The class by its title,
 * linked to its page; who asked; what is asked, a move as its meetings and its area as they stand and as
 * asked, side by side, a cancel in words; the reason; and the day. While it waits, Approve
 * ({@see ApproveChangeRequest}), with Approve anyway after a double booking, and Decline, which opens its
 * form ({@see ShowDeclineChangeRequest}), each drawn disabled for an admin who may not decide requests.
 * A request decided or withdrawn says how it stands, by whom and when, with the admin's words where it
 * was declined, and offers nothing.
 */
final readonly class ShowChangeRequest
{
    /** The page's title. */
    public const string TITLE = 'Request from an instructor';

    /** The parts Approve and Decline's save redraw (public/assets/parts.js): the head with its actions, and everything under it, since a decided request offers nothing more. */
    public const string WHOLE = 'requestHead requestBody';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key Approve carries.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  What the admin may do.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
        private CurrentPerson $person,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $eventChangeRequestId  The request, from the path.
     *
     * @throws NotFoundHttpException For a request of another class.
     */
    public function __invoke(Request $request, string $eventId, string $eventChangeRequestId): Response
    {
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $managed = $this->api->readEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readEvent', self::TITLE);
        }
        $asked = $this->api->readEventChangeRequest($eventChangeRequestId);
        if ($asked instanceof Refusal) {
            return $this->answers->refusedPage($asked, 'readEventChangeRequest', self::TITLE);
        }
        if ($asked->event->id !== $eventId) {
            throw new NotFoundHttpException('The class has no such request.');
        }

        return new Response($this->views->make('admin.events.changeRequest', [
            'event' => $managed,
            'asked' => $asked,
            'rows' => self::rows($managed, $asked),
            'approveKey' => $this->keys->forForm($request, ApproveChangeRequest::FORM),
            'mayDecide' => $this->person->holds(PermissionKey::EventsChangeRequestDecide),
        ])->render());
    }

    /**
     * A move side by side: each meeting as it stands and as asked, the new ones asked, and the area. Each
     * row is its heading, then a start and an end, or words; there are none for a cancel.
     *
     * @param  CalendarEvent  $event  The class as it stands.
     * @param  EventChangeRequest  $asked  The request.
     * @return list<array{label: string, now: string|list<?\DateTimeImmutable>|null, asked: string|list<?\DateTimeImmutable>}>
     */
    private static function rows(CalendarEvent $event, EventChangeRequest $asked): array
    {
        $move = $asked->move;
        if ($move === null) {
            return [];
        }
        $byId = [];
        foreach ($move->meetings ?? [] as $meeting) {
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
                'asked' => $move->meetings === null ? 'Unchanged' : ($to === null ? 'Removed' : self::asked($to)),
            ];
        }
        foreach ($move->meetings ?? [] as $meeting) {
            if ($meeting->meetingId === null || ! in_array($meeting->meetingId, $standing, true)) {
                $rows[] = ['label' => 'New meeting', 'now' => null, 'asked' => self::asked($meeting)];
            }
        }
        $rows[] = ['label' => 'Area', 'now' => EventWords::place($event->place), 'asked' => $move->area->name ?? 'Unchanged'];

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
