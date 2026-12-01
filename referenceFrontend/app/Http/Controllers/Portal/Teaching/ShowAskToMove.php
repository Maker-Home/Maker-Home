<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\ClassSchedulingOptions;
use App\ApiClient\CurrentToken;
use App\ApiClient\EventPlaceType;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\MeetingChoice;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{eventId}/changeRequests/move`: Ask to move, the form an instructor asks for a
 * class they teach to be moved with (docs/design.md EVT-11, POR-12), a page of its own that opens in the
 * modal. For each meeting its date, start time and end time, filled with what stands, in the organization's
 * time zone. Where the page knows the length its course states (`readClassScheduling`), End time is not a
 * field: the end is shown, worked out from the start, as Schedule a class shows it, and none is sent. Where
 * it cannot know it (a person no longer on the course's list), End time stays a field. Area, a choice among the areas a class may be held in, the present one chosen; Reason; and
 * Send request ({@see RequestChange}). The areas are those `readClassScheduling` gives a person who may
 * schedule a class; for anyone else no read gives them, and the form asks the times and the reason alone.
 * A refusal comes back in the server's words, at its field, with what was typed kept; a double booking
 * comes back as Schedule a class shows it, with Move anyway beside the form's button. Where the event
 * answers that a change by this person would be made at once (`yours.mayMoveOrCancel`), the page is Move
 * this class and its button Move, and the form says so to {@see RequestChange}.
 */
final readonly class ShowAskToMove
{
    /** The page's title. */
    public const string TITLE = 'Ask to move';

    /** The page's title where the move would be made at once. */
    public const string TITLE_AT_ONCE = 'Move this class';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in, and whether they may schedule a class.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $this->access->token();
        $event = $this->pool->readEvent($eventId)->answer();
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', self::TITLE);
        }
        $zone = $this->organization->zone();
        $options = $this->options();
        $length = self::lengthOf($event, $options);
        $refused = FormFaults::fromSession($this->session)->form === RequestChange::MOVE_FORM;
        $atOnce = $event->yours?->mayMoveOrCancel === true;
        $rows = [];
        foreach (MeetingChoice::ordered($event->meetings) as $index => $meeting) {
            $row = [
                'id' => $meeting->id,
                'date' => $meeting->startsAt->setTimezone($zone)->format('Y-m-d'),
                'startTime' => $meeting->startsAt->setTimezone($zone)->format('H:i'),
                'endTime' => $meeting->endsAt->setTimezone($zone)->format('H:i'),
            ];
            $date = $refused ? $request->old('meetings.'.$index.'.date') : null;
            $start = $refused ? $request->old('meetings.'.$index.'.startTime') : null;
            $starts = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', (is_string($date) ? $date : $row['date']).' '.(is_string($start) ? $start : $row['startTime']), $zone);
            $row['endShown'] = $length === null ? null : ($starts instanceof \DateTimeImmutable ? $starts->modify('+'.$length.' seconds')->format('g:i a') : '');
            $rows[] = $row;
        }

        return new Response($this->views->make('portal.teaching.askToMove', [
            'event' => $event,
            'title' => $atOnce ? self::TITLE_AT_ONCE : self::TITLE,
            'save' => $atOnce ? 'Move' : 'Send request',
            'atOnce' => $atOnce,
            'rows' => $rows,
            'areas' => self::areas($event, $options),
            'areaNow' => self::areaOf($event),
            'faults' => FormFaults::fromSession($this->session),
            'form' => RequestChange::MOVE_FORM,
            'action' => $this->urls->route('portal.teaching.changeRequests.send', ['eventId' => $event->id]),
            'back' => $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
            'idempotencyKey' => $this->keys->forForm($request, RequestChange::MOVE_FORM),
        ])->render());
    }

    /**
     * What the form that schedules a class reads for this person: the courses they teach, with their
     * lengths, and the areas; null where no read gives it to them.
     */
    private function options(): ?ClassSchedulingOptions
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken || ! $token->schedulesClasses) {
            return null;
        }
        $options = $this->pool->readClassScheduling($token->person->id)->answer();

        return $options instanceof ClassSchedulingOptions ? $options : null;
    }

    /**
     * How long a meeting of the class's course is, where the page can know it; null where the course
     * states no length or the person's courses do not include it.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  ?ClassSchedulingOptions  $options  The person's courses; null where none can be read.
     */
    private static function lengthOf(CalendarEvent $event, ?ClassSchedulingOptions $options): ?int
    {
        foreach ($options->courses ?? [] as $course) {
            if ($event->course !== null && $course->id === $event->course->id) {
                return $course->lengthSeconds;
            }
        }

        return null;
    }

    /**
     * The areas the class may be held in, the present one among them where it was retired since; empty
     * where no read gives them to this person.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  ?ClassSchedulingOptions  $options  What the person may read; null where none can be read.
     * @return list<array{id: string, name: string}>
     */
    private static function areas(CalendarEvent $event, ?ClassSchedulingOptions $options): array
    {
        if ($options === null || $options->areas === []) {
            return [];
        }
        $areas = array_map(static fn (Reference $area): array => ['id' => $area->id, 'name' => $area->name], $options->areas);
        $present = $event->place?->type === EventPlaceType::Area ? $event->place->area : null;
        if ($present !== null && ! in_array($present->id, array_column($areas, 'id'), true)) {
            array_unshift($areas, ['id' => $present->id, 'name' => $present->name]);
        }

        return $areas;
    }

    /**
     * The area the class is held in now; empty where it is held elsewhere or nowhere yet.
     *
     * @param  CalendarEvent  $event  The class.
     */
    public static function areaOf(CalendarEvent $event): string
    {
        return $event->place?->type === EventPlaceType::Area ? ($event->place->area->id ?? '') : '';
    }
}
