<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Sessions\SessionPlaceType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Sessions\Session;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\AttachedDocuments;
use App\Support\Areas\AreaChain;
use App\Support\Sessions\SessionRuleSet;

/**
 * What an event asks to be signed, decided here alone (docs/design.md ACC-30, AGR-4, AGR-5, CNT-7, EVT-1), each
 * document once, in this order: for a session whose program's `agreementsAsked` is on, every class's among them, first the
 * agreements required for classes and events, in the order they were made, then the agreements its place
 * requires, read by the function the door reads ({@see AreaRequirements::agreementsOfEach()}): an event held in
 * areas asks the chain of every area it books, retired or not; one held elsewhere, or with no place
 * yet, what the areas at the top list. A session held online asks none of either. Then, for a class, each
 * document its program carries that must be signed and is not retired, in the program's order. Only agreements are asked,
 * never the ID check. Nothing is stored or cached: each read asks the lists as they stand (P6), in a fixed
 * number of statements however many sessions and documents.
 */
final readonly class SessionAgreements
{
    /**
     * @param  SessionRules  $rules  Whether each event asks the agreements of its place: its program's, a class always.
     * @param  AreaRequirements  $requirements  What each place's areas list.
     * @param  AttachedDocuments  $attached  Each program's documents.
     * @param  AgreementDocuments  $documents  The agreements required for classes and events, and the current version of each document asked.
     * @param  SessionRepository  $repository  The areas each session books.
     */
    public function __construct(
        private SessionRules $rules,
        private AreaRequirements $requirements,
        private AttachedDocuments $attached,
        private AgreementDocuments $documents,
        private SessionRepository $repository,
    ) {}

    /**
     * What each of some sessions asks to be signed, each document with the version it stands at.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  ?array<int, SessionRuleSet>  $rules  What each is, as read already; null to read it here.
     * @return array<int, list<array{document: Document, version: DocumentVersion}>> By the sessions' row keys, each in order; empty for a session that asks nothing.
     */
    public function ofEach(array $sessions, ?array $rules = null): array
    {
        if ($sessions === []) {
            return [];
        }
        $rules ??= $this->rules->of($sessions);
        $programKeys = array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions)));
        $carried = $this->attached->ofPrograms($programKeys);
        $chainOf = $this->chainsOf(array_values(array_filter($sessions, static fn (Session $session): bool => $rules[$session->id]->agreementsAsked)));
        $chains = [];
        $chainIndex = [];
        foreach ($chainOf as $sessionKey => $own) {
            foreach ($own as $chain) {
                $chainIndex[$sessionKey][] = count($chains);
                $chains[] = $chain;
            }
        }
        $required = $chains === [] ? [] : $this->requirements->agreementsOfEach($chains);
        $everywhere = $chains === [] ? [] : $this->documents->requiredFor(AgreementRequiredFor::Events);
        $documentsOf = [];
        $all = [];
        foreach ($sessions as $session) {
            $documents = [];
            foreach (isset($chainIndex[$session->id]) ? $everywhere : [] as $agreement) {
                $documents[$agreement->id] ??= $agreement;
            }
            foreach ($chainIndex[$session->id] ?? [] as $index) {
                foreach ($required[$index] as $agreement) {
                    $documents[$agreement->id] ??= $agreement;
                }
            }
            foreach ($carried[$session->program_id] ?? [] as $document) {
                if ($document->mustBeSigned() && $document->retired_at === null) {
                    $documents[$document->id] ??= $document;
                }
            }
            $documentsOf[$session->id] = $documents;
            $all += $documents;
        }
        $current = $all === [] ? [] : $this->documents->currentVersions(array_values($all));
        $asked = [];
        foreach ($documentsOf as $sessionKey => $documents) {
            $asked[$sessionKey] = array_values(array_map(static fn (Document $document): array => ['document' => $document, 'version' => $current[$document->id]], $documents));
        }

        return $asked;
    }

    /**
     * The chains of each session's place that ask what its place requires: for a session in areas, the chain of
     * each area it books, each area once, in the order first named, read with every area above in
     * two statements however many, retired areas included (EVT-25); the empty chain, which reads what the
     * areas at the top list, for a session held elsewhere, with no place yet, or in areas with none named yet.
     * A session held online has none, and is left out.
     *
     * @param  list<Session>  $sessions  The sessions that ask the agreements of their place.
     * @return array<int, list<AreaChain>> By the sessions' row keys.
     */
    private function chainsOf(array $sessions): array
    {
        $booked = $this->repository->areasOf($sessions);
        $named = [];
        $areaKeys = [];
        foreach ($sessions as $session) {
            $named[$session->id] = [];
            if ($session->place_type !== SessionPlaceType::Area) {
                continue;
            }
            foreach ($booked[$session->id] ?? [] as $area) {
                $named[$session->id][$area->areaKey] = $area->areaKey;
                $areaKeys[$area->areaKey] = $area->areaKey;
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
        foreach ($sessions as $session) {
            if ($session->place_type === SessionPlaceType::Online) {
                continue;
            }
            $own = [];
            foreach ($named[$session->id] as $key) {
                if (isset($areas[$key])) {
                    $own[] = AreaChain::of($areas[$key], $above);
                }
            }
            $chains[$session->id] = $own === [] ? [new AreaChain([])] : $own;
        }

        return $chains;
    }
}
