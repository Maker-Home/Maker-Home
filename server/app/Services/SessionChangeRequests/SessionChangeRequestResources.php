<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\Sessions\AreaRepository;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Http\Resources\Calendar\CalendarArea;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequest as SessionChangeRequestResource;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequestMove;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * The answers of requests to move or cancel a class (docs/design.md EVT-11): each with its session's title,
 * who asked and who decided, and what a move asks, for a page in a fixed number of statements.
 */
final readonly class SessionChangeRequestResources
{
    /**
     * @param  SessionRules  $rules  Each session's title.
     * @param  AreaRepository  $areas  The areas a move asks.
     * @param  IntegrationKeyService  $keys  The id of a key that decided one.
     * @param  SessionChangeRequestVisibility  $visibility  Whether a reader is given the request.
     */
    public function __construct(
        private SessionRules $rules,
        private AreaRepository $areas,
        private IntegrationKeyService $keys,
        private SessionChangeRequestVisibility $visibility,
    ) {}

    /**
     * A request as its read gives it to the caller: to one who reads every request, and to the instructor who
     * asked it; null to anyone else, another instructor of the class among them.
     *
     * @param  SessionChangeRequest  $request  The request.
     * @param  Caller  $caller  Who reads it.
     */
    public function read(SessionChangeRequest $request, Caller $caller): ?SessionChangeRequestResource
    {
        if (! $this->visibility->sees($caller, $request)) {
            return null;
        }

        return $this->of([$request])[0];
    }

    /**
     * The answers for requests, in the order given.
     *
     * @param  list<SessionChangeRequest>  $requests  The requests.
     * @return list<SessionChangeRequestResource>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_map(static fn (SessionChangeRequest $request): int => $request->session_id, $requests))))->get()->all());
        $byKey = [];
        foreach ($sessions as $session) {
            $byKey[$session->id] = $session;
        }
        $titles = [];
        foreach ($this->rules->of($sessions) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $personKeys = [];
        foreach ($requests as $request) {
            $personKeys[] = $request->requested_by_person_id;
            if ($request->decided_by_person_id !== null) {
                $personKeys[] = $request->decided_by_person_id;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $keys = $this->keys->referencesOf(array_map(static fn (SessionChangeRequest $request): ?int => $request->decided_by_integration_key_id, $requests));
        $areaIds = [];
        foreach ($requests as $request) {
            foreach ($request->areas ?? [] as $area) {
                $areaIds[$area['areaId']] = $area['areaId'];
            }
        }
        // The areas the moves name, read at once however many requests and areas the page holds.
        $areas = [];
        foreach ($this->areas->getByIds(array_values($areaIds)) as $areaId => $found) {
            $id = PublicId::fromText($found->id);
            if ($id instanceof PublicId) {
                $areas[$areaId] = Reference::byId($id, $found->name);
            }
        }

        return array_map(static function (SessionChangeRequest $request) use ($byKey, $titles, $people, $keys, $areas): SessionChangeRequestResource {
            $asker = $people->get($request->requested_by_person_id);
            $decider = $request->decided_by_person_id === null ? null : $people->get($request->decided_by_person_id);
            $move = $request->type !== SessionChangeRequestType::Move || $request->starts_at === null || $request->ends_at === null ? null : new SessionChangeRequestMove(
                $request->starts_at,
                $request->ends_at,
                array_values(array_filter(array_map(static fn (array $area): ?CalendarArea => isset($areas[$area['areaId']]) ? new CalendarArea(
                    $areas[$area['areaId']],
                    $area['startsAt'] === null ? null : CarbonImmutable::parse($area['startsAt']),
                    $area['endsAt'] === null ? null : CarbonImmutable::parse($area['endsAt']),
                ) : null, $request->areas ?? []))),
            );

            return new SessionChangeRequestResource(
                $request->publicId(),
                Reference::byId($byKey[$request->session_id]->publicId(), $titles[$request->session_id] ?? ''),
                $asker instanceof Person ? Reference::of($asker) : null,
                $request->type,
                $move,
                $request->reason,
                $request->state,
                $request->automatic(),
                $request->created_at,
                $decider instanceof Person ? Reference::of($decider) : null,
                $request->decided_by_integration_key_id === null ? null : ($keys[$request->decided_by_integration_key_id] ?? null),
                $request->decided_at,
                $request->decline_reason,
            );
        }, $requests);
    }
}
