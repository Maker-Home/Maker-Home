<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Enums\SessionRequests\SessionRequestStatus;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\ProgramSuggestion;
use App\Http\Resources\SessionRequests\SessionRequest as SessionRequestResource;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRules;
use App\Support\Sessions\SessionRuleSet;

/**
 * The answers of session requests (docs/design.md EVT-17): each with its person, its program, a suggestion's
 * area, its class, its status and how many messages its thread holds, for a page in a fixed number of
 * statements.
 */
final readonly class SessionRequestResources
{
    /**
     * @param  SessionRules  $rules  Each session's title: its program's name as the class keeps it, a past session's as it was.
     * @param  SessionRequestMessages  $messages  How many messages each thread holds.
     */
    public function __construct(
        private SessionRules $rules,
        private SessionRequestMessages $messages,
    ) {}

    /**
     * The answers for requests, in the order given.
     *
     * @param  list<SessionRequest>  $requests  The requests.
     * @return list<SessionRequestResource>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (SessionRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $programs = Program::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (SessionRequest $request): ?int => $request->program_id, $requests)))))->get()->keyBy('id');
        $areas = Area::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (SessionRequest $request): ?int => $request->area_id, $requests)))))->get()->keyBy('id');
        $may = $this->messages->mayMessage(array_values(array_filter($requests, static fn (SessionRequest $request): bool => $request->area_id !== null)));
        $counts = $this->messages->countsOf(array_values(array_map(static fn (SessionRequest $request): int => $request->id, array_filter($requests, static fn (SessionRequest $request): bool => $request->area_id !== null))));
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (SessionRequest $request): ?int => $request->session_id, $requests)))))->get()->all());
        $titles = array_map(static fn (SessionRuleSet $set): string => $set->title, $this->rules->of($sessions));
        $classes = [];
        foreach ($sessions as $session) {
            $classes[$session->id] = new SessionSummary($session->publicId(), $titles[$session->id], $session->starts_at);
        }

        return array_map(static function (SessionRequest $request) use ($people, $programs, $areas, $classes, $counts, $may): SessionRequestResource {
            $person = $people->get($request->person_id);
            $program = $request->program_id === null ? null : $programs->get($request->program_id);
            $area = $request->area_id === null ? null : $areas->get($request->area_id);

            return new SessionRequestResource(
                $request->publicId(),
                $person instanceof Person ? Reference::of($person) : null,
                $program instanceof Program ? Reference::ofAny($program) : null,
                $request->suggested_name === null ? null : new ProgramSuggestion($request->suggested_name, (string) $request->suggested_description, $area instanceof Area ? Reference::of($area) : null),
                $request->weekdayList(),
                $request->timeOfDayList(),
                SessionRequestStatus::of($request->ended_as),
                $request->session_id === null ? null : ($classes[$request->session_id] ?? null),
                $request->created_at,
                $request->ended_at,
                $counts[$request->id] ?? 0,
                $may[$request->id] ?? false,
            );
        }, $requests);
    }
}
