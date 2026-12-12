<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Enums\ClassRequests\ClassRequestStatus;
use App\Http\Resources\ClassRequests\ClassRequest as ClassRequestResource;
use App\Http\Resources\ClassRequests\ClassSuggestion;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Reference;
use App\Models\Areas\Area;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Support\Events\EventRuleSet;

/**
 * The answers of class requests (docs/design.md EVT-17): each with its person, its course, a suggestion's
 * area, its class, its status and how many messages its thread holds, for a page in a fixed number of
 * statements.
 */
final readonly class ClassRequestResources
{
    /**
     * @param  EventRepository  $events  The classes' first meetings.
     * @param  EventRules  $rules  Each class's title: its course's name as the class keeps it, a past class's as it was.
     * @param  ClassRequestMessages  $messages  How many messages each thread holds.
     */
    public function __construct(
        private EventRepository $events,
        private EventRules $rules,
        private ClassRequestMessages $messages,
    ) {}

    /**
     * The answers for requests, in the order given.
     *
     * @param  list<ClassRequest>  $requests  The requests.
     * @return list<ClassRequestResource>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (ClassRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $courses = Course::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ClassRequest $request): ?int => $request->course_id, $requests)))))->get()->keyBy('id');
        $areas = Area::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ClassRequest $request): ?int => $request->area_id, $requests)))))->get()->keyBy('id');
        $may = $this->messages->mayMessage(array_values(array_filter($requests, static fn (ClassRequest $request): bool => $request->area_id !== null)));
        $counts = $this->messages->countsOf(array_values(array_map(static fn (ClassRequest $request): int => $request->id, array_filter($requests, static fn (ClassRequest $request): bool => $request->area_id !== null))));
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ClassRequest $request): ?int => $request->event_id, $requests)))))->get()->all());
        $meetings = $this->events->meetingsOf($events);
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of($events));
        $classes = [];
        foreach ($events as $event) {
            $classes[$event->id] = new ClassSummary($event->publicId(), $titles[$event->id], ($meetings[$event->id] ?? [])[0]->starts_at ?? null);
        }

        return array_map(static function (ClassRequest $request) use ($people, $courses, $areas, $classes, $counts, $may): ClassRequestResource {
            $person = $people->get($request->person_id);
            $course = $request->course_id === null ? null : $courses->get($request->course_id);
            $area = $request->area_id === null ? null : $areas->get($request->area_id);

            return new ClassRequestResource(
                $request->publicId(),
                $person instanceof Person ? Reference::of($person) : null,
                $course instanceof Course ? Reference::ofAny($course) : null,
                $request->suggested_name === null ? null : new ClassSuggestion($request->suggested_name, (string) $request->suggested_description, $area instanceof Area ? Reference::of($area) : null),
                $request->weekdayList(),
                $request->timeOfDayList(),
                ClassRequestStatus::of($request->ended_as),
                $request->event_id === null ? null : ($classes[$request->event_id] ?? null),
                $request->created_at,
                $request->ended_at,
                $counts[$request->id] ?? 0,
                $may[$request->id] ?? false,
            );
        }, $requests);
    }
}
