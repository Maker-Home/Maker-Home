<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\Events\AreaRepository;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Http\Resources\Calendar\MeetingArea;
use App\Http\Resources\EventChangeRequests\EventChangeRequest as EventChangeRequestResource;
use App\Http\Resources\EventChangeRequests\EventChangeRequestMeeting;
use App\Http\Resources\EventChangeRequests\EventChangeRequestMove;
use App\Http\Resources\Reference;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * The answers of requests to move or cancel a class (docs/design.md EVT-11): each with its class's title,
 * who asked and who decided, and what a move asks, for a page in a fixed number of statements.
 */
final readonly class EventChangeRequestResources
{
    /**
     * @param  EventRules  $rules  Each class's title.
     * @param  AreaRepository  $areas  The areas a move asks.
     * @param  IntegrationKeyService  $keys  The id of a key that decided one.
     * @param  EventChangeRequestVisibility  $visibility  Whether a reader is given the request.
     */
    public function __construct(
        private EventRules $rules,
        private AreaRepository $areas,
        private IntegrationKeyService $keys,
        private EventChangeRequestVisibility $visibility,
    ) {}

    /**
     * A request as its read gives it to the caller: to one who reads every request, and to the instructor who
     * asked it; null to anyone else, another instructor of the class among them.
     *
     * @param  EventChangeRequest  $request  The request.
     * @param  Caller  $caller  Who reads it.
     */
    public function read(EventChangeRequest $request, Caller $caller): ?EventChangeRequestResource
    {
        if (! $this->visibility->sees($caller, $request)) {
            return null;
        }

        return $this->of([$request])[0];
    }

    /**
     * The answers for requests, in the order given.
     *
     * @param  list<EventChangeRequest>  $requests  The requests.
     * @return list<EventChangeRequestResource>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_map(static fn (EventChangeRequest $request): int => $request->event_id, $requests))))->get()->all());
        $byKey = [];
        foreach ($events as $event) {
            $byKey[$event->id] = $event;
        }
        $titles = [];
        foreach ($this->rules->of($events) as $key => $set) {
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
        $keys = $this->keys->referencesOf(array_map(static fn (EventChangeRequest $request): ?int => $request->decided_by_integration_key_id, $requests));
        $areaIds = [];
        foreach ($requests as $request) {
            foreach ($request->meetings ?? [] as $meeting) {
                foreach ($meeting['areas'] as $area) {
                    $areaIds[$area['areaId']] = $area['areaId'];
                }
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

        return array_map(static function (EventChangeRequest $request) use ($byKey, $titles, $people, $keys, $areas): EventChangeRequestResource {
            $asker = $people->get($request->requested_by_person_id);
            $decider = $request->decided_by_person_id === null ? null : $people->get($request->decided_by_person_id);
            $move = $request->type !== EventChangeRequestType::Move ? null : new EventChangeRequestMove(
                array_map(static fn (array $meeting): EventChangeRequestMeeting => new EventChangeRequestMeeting(
                    $meeting['meetingId'],
                    CarbonImmutable::parse($meeting['startsAt']),
                    $meeting['endsAt'] === null ? null : CarbonImmutable::parse($meeting['endsAt']),
                    array_values(array_filter(array_map(static fn (array $area): ?MeetingArea => isset($areas[$area['areaId']]) ? new MeetingArea(
                        $areas[$area['areaId']],
                        $area['startsAt'] === null ? null : CarbonImmutable::parse($area['startsAt']),
                        $area['endsAt'] === null ? null : CarbonImmutable::parse($area['endsAt']),
                    ) : null, $meeting['areas']))),
                ), self::inOrder($request->meetings ?? [])),
            );

            return new EventChangeRequestResource(
                $request->publicId(),
                Reference::byId($byKey[$request->event_id]->publicId(), $titles[$request->event_id] ?? ''),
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

    /**
     * A move's meetings, the first first.
     *
     * @param  list<array{meetingId: ?string, startsAt: string, endsAt: ?string, areas: list<array{areaId: string, startsAt: ?string, endsAt: ?string}>}>  $meetings  The meetings as kept.
     * @return list<array{meetingId: ?string, startsAt: string, endsAt: ?string, areas: list<array{areaId: string, startsAt: ?string, endsAt: ?string}>}>
     */
    private static function inOrder(array $meetings): array
    {
        usort($meetings, static fn (array $one, array $other): int => strcmp($one['startsAt'], $other['startsAt']));

        return $meetings;
    }
}
