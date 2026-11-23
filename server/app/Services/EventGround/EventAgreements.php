<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Enums\Events\EventPlaceType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\AttachedDocuments;
use App\Services\Events\EventRules;
use App\Support\Areas\AreaChain;

/**
 * What an event asks to be signed, decided here alone (docs/design.md ACC-30, AGR-4, AGR-5, CNT-7), each
 * document once, in this order: where the event's on/off is on (a general event's own, a class's course's), the
 * agreements its place requires, read by the function the door reads ({@see AreaRequirements::agreementsOfEach()}):
 * an event held in an area asks that area's chain, retired or not; one held elsewhere, or with no place yet, what
 * the areas at the top list; one held online, none. Then, whatever the on/off says, each document a class's
 * course carries that must be signed and is not retired, in the course's order. Only agreements are asked,
 * never the ID check. Nothing is stored or cached: each read asks the lists as they stand (P6), in a fixed
 * number of statements however many events and documents.
 */
final readonly class EventAgreements
{
    /**
     * @param  EventRules  $rules  Whether each event's on/off is on.
     * @param  AreaRequirements  $requirements  What each place's areas list.
     * @param  AttachedDocuments  $attached  Each course's documents.
     * @param  AgreementDocuments  $documents  The current version of each document asked.
     */
    public function __construct(
        private EventRules $rules,
        private AreaRequirements $requirements,
        private AttachedDocuments $attached,
        private AgreementDocuments $documents,
    ) {}

    /**
     * What each of some events asks to be signed, each document with the version it stands at.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<array{document: Document, version: DocumentVersion}>> By the events' row keys, each in order; empty for an event that asks nothing.
     */
    public function ofEach(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $rules = $this->rules->of($events);
        $courseKeys = array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events), static fn (?int $key): bool => $key !== null)));
        $carried = $courseKeys === [] ? [] : $this->attached->ofCourses($courseKeys);
        $chainOf = $this->chainsOf(array_values(array_filter($events, static fn (Event $event): bool => $rules[$event->id]->agreementsAsked)));
        $chains = array_values($chainOf);
        $chainIndex = array_flip(array_keys($chainOf));
        $required = $chains === [] ? [] : $this->requirements->agreementsOfEach($chains);
        $documentsOf = [];
        $all = [];
        foreach ($events as $event) {
            $documents = [];
            foreach (isset($chainIndex[$event->id]) ? $required[$chainIndex[$event->id]] : [] as $agreement) {
                $documents[$agreement->id] ??= $agreement;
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
     * The chain of each event's place that asks what its place requires: an area's chain, read with every area
     * above in two statements however many, retired areas included (EVT-25); the empty chain, which reads what
     * the areas at the top list, for an event held elsewhere or with no place yet. An event held online has
     * none, and is left out.
     *
     * @param  list<Event>  $events  The events whose on/off is on.
     * @return array<int, AreaChain> By the events' row keys.
     */
    private function chainsOf(array $events): array
    {
        $areaKeys = [];
        foreach ($events as $event) {
            if ($event->place_type === EventPlaceType::Area && $event->area_id !== null) {
                $areaKeys[$event->area_id] = $event->area_id;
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
            if ($event->place_type === EventPlaceType::Area && $event->area_id !== null) {
                $area = $areas[$event->area_id] ?? null;
                $chains[$event->id] = $area === null ? new AreaChain([]) : AreaChain::of($area, $above);

                continue;
            }
            $chains[$event->id] = new AreaChain([]);
        }

        return $chains;
    }
}
