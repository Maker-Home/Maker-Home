<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Enums\ClassRequests\ClassRequestStatus;
use App\Http\Resources\ClassRequests\ClassRequest as ClassRequestAnswer;
use App\Http\Resources\ClassRequests\ClassSuggestion;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Events\EventRules;
use App\Support\Events\EventRuleSet;

/**
 * The answers of class requests (docs/design.md EVT-17): each with its person, its course, its class and
 * its status, for a page in a fixed number of statements.
 */
final readonly class ClassRequestAnswers
{
    /**
     * @param  EventBook  $events  The classes' first meetings.
     * @param  EventRules  $rules  Each class's title: its course's name as the class keeps it, a past class's as it was.
     */
    public function __construct(
        private EventBook $events,
        private EventRules $rules,
    ) {}

    /**
     * The answers for requests, in the order given.
     *
     * @param  list<ClassRequest>  $requests  The requests.
     * @return list<ClassRequestAnswer>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (ClassRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $courses = Course::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ClassRequest $request): ?int => $request->course_id, $requests)))))->get()->keyBy('id');
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ClassRequest $request): ?int => $request->event_id, $requests)))))->get()->all());
        $meetings = $this->events->meetingsOf($events);
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of($events));
        $classes = [];
        foreach ($events as $event) {
            $classes[$event->id] = new ClassSummary($event->publicId(), $titles[$event->id], ($meetings[$event->id] ?? [])[0]->starts_at ?? null);
        }

        return array_map(static function (ClassRequest $request) use ($people, $courses, $classes): ClassRequestAnswer {
            $person = $people->get($request->person_id);
            $course = $request->course_id === null ? null : $courses->get($request->course_id);

            return new ClassRequestAnswer(
                $request->publicId(),
                $person instanceof Person ? PersonSummary::of($person) : null,
                $course instanceof Course ? CourseSummary::of($course) : null,
                $request->suggested_name === null ? null : new ClassSuggestion($request->suggested_name, (string) $request->suggested_description),
                $request->weekdayList(),
                $request->timeOfDayList(),
                ClassRequestStatus::of($request->ended_as),
                $request->event_id === null ? null : ($classes[$request->event_id] ?? null),
                $request->created_at,
                $request->ended_at,
            );
        }, $requests);
    }
}
