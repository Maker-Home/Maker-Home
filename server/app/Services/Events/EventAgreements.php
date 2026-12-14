<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Events\EventPlaceType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\AttachedDocuments;
use App\Support\Areas\AreaChain;
use App\Support\Events\EventRuleSet;

/**
 * What an event asks to be signed, decided here alone (docs/design.md ACC-30, AGR-4, AGR-5, CNT-7, EVT-1), each
 * document once, in this order: for a class, and a general event whose `agreementsAsked` is on, first the
 * agreements required for classes and events, in the order they were made, then the agreements its place
 * requires, read by the function the door reads ({@see AreaRequirements::agreementsOfEach()}): an event held in
 * areas asks the chain of every area its meetings name, retired or not; one held elsewhere, or with no place
 * yet, what the areas at the top list. An event held online asks none of either. Then, for a class, each
 * document its course carries that must be signed and is not retired, in the course's order. Only agreements are asked,
 * never the ID check. Nothing is stored or cached: each read asks the lists as they stand (P6), in a fixed
 * number of statements however many events and documents.
 */
final readonly class EventAgreements
{
    /**
     * @param  EventRules  $rules  Whether each event asks the agreements of its place: a class always, a general event by its own.
     * @param  AreaRequirements  $requirements  What each place's areas list.
     * @param  AttachedDocuments  $attached  Each course's documents.
     * @param  AgreementDocuments  $documents  The agreements required for classes and events, and the current version of each document asked.
     * @param  EventRepository  $repository  The areas each event's meetings name.
     */
    public function __construct(
        private EventRules $rules,
        private AreaRequirements $requirements,
        private AttachedDocuments $attached,
        private AgreementDocuments $documents,
        private EventRepository $repository,
    ) {}

    /**
     * What each of some events asks to be signed, each document with the version it stands at.
     *
     * @param  list<Event>  $events  The events.
     * @param  ?array<int, EventRuleSet>  $rules  What each is, as read already; null to read it here.
     * @return array<int, list<array{document: Document, version: DocumentVersion}>> By the events' row keys, each in order; empty for an event that asks nothing.
     */
    public function ofEach(array $events, ?array $rules = null): array
    {
        if ($events === []) {
            return [];
        }
        $rules ??= $this->rules->of($events);
        $courseKeys = array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null)));
        $carried = $courseKeys === [] ? [] : $this->attached->ofCourses($courseKeys);
        $chainOf = $this->chainsOf(array_values(array_filter($events, static fn (Event $event): bool => $rules[$event->id]->agreementsAsked)));
        $chains = [];
        $chainIndex = [];
        foreach ($chainOf as $eventKey => $own) {
            foreach ($own as $chain) {
                $chainIndex[$eventKey][] = count($chains);
                $chains[] = $chain;
            }
        }
        $required = $chains === [] ? [] : $this->requirements->agreementsOfEach($chains);
        $everywhere = $chains === [] ? [] : $this->documents->requiredFor(AgreementRequiredFor::Events);
        $documentsOf = [];
        $all = [];
        foreach ($events as $event) {
            $documents = [];
            foreach (isset($chainIndex[$event->id]) ? $everywhere : [] as $agreement) {
                $documents[$agreement->id] ??= $agreement;
            }
            foreach ($chainIndex[$event->id] ?? [] as $index) {
                foreach ($required[$index] as $agreement) {
                    $documents[$agreement->id] ??= $agreement;
                }
            }
            foreach ($event->course_id === null ? [] : ($carried[$event->course_id] ?? []) as $document) {
                if ($document->mustBeSigned() && $document->retired_at === null) {
                    $documents[$document->id] ??= $document;
                }
            }
            $documentsOf[$event->id] = $documents;
            $all += $documents;
        }
        $current = $all === [] ? [] : $this->documents->currentVersions(array_values($all));
        $asked = [];
        foreach ($documentsOf as $eventKey => $documents) {
            $asked[$eventKey] = array_values(array_map(static fn (Document $document): array => ['document' => $document, 'version' => $current[$document->id]], $documents));
        }

        return $asked;
    }

    /**
     * The chains of each event's place that ask what its place requires: for an event in areas, the chain of
     * each area its meetings name, each area once, in the order first named, read with every area above in
     * two statements however many, retired areas included (EVT-25); the empty chain, which reads what the
     * areas at the top list, for an event held elsewhere, with no place yet, or in areas with none named yet.
     * An event held online has none, and is left out.
     *
     * @param  list<Event>  $events  The events that ask the agreements of their place.
     * @return array<int, list<AreaChain>> By the events' row keys.
     */
    private function chainsOf(array $events): array
    {
        $meetings = $this->repository->meetingsOf($events);
        $meetingAreas = $this->repository->meetingAreasOf($events);
        $named = [];
        $areaKeys = [];
        foreach ($events as $event) {
            $named[$event->id] = [];
            if ($event->place_type !== EventPlaceType::Area) {
                continue;
            }
            foreach ($meetings[$event->id] ?? [] as $meeting) {
                foreach ($meetingAreas[$meeting->id] ?? [] as $area) {
                    $named[$event->id][$area->areaKey] = $area->areaKey;
                    $areaKeys[$area->areaKey] = $area->areaKey;
                }
            }
        }
        $areas = [];
        $above = [];
        if ($areaKeys !== []) {
            /** @var list<Area> $read */
            $read = array_values(Area::query()->whereIn('id', array_values($areaKeys))->get()->all());
            foreach ($read as $area) {
                $areas[$area->id] = $area;
            }
            $above = Area::above($read);
        }
        $chains = [];
        foreach ($events as $event) {
            if ($event->place_type === EventPlaceType::Online) {
                continue;
            }
            $own = [];
            foreach ($named[$event->id] as $key) {
                if (isset($areas[$key])) {
                    $own[] = AreaChain::of($areas[$key], $above);
                }
            }
            $chains[$event->id] = $own === [] ? [new AreaChain([])] : $own;
        }

        return $chains;
    }
}
