<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\Requirements\RequirementHolderType;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Requirements\Requirement;
use App\Services\Requirements\Requirements;
use App\Support\Areas\AreaChain;
use App\Support\Areas\AreaRequirement;
use App\Support\Requirements\RequirementToSet;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a person must have to be in a place (docs/design.md ACC-30): the agreements and the ID check an area
 * lists, which every area inside it and every tool in it asks too. An area's list is a list of requirements as a
 * certification's is ({@see Requirements}), written whole and audited, and it never names a credential. A place
 * in no area, a tool or hardware placed nowhere or a session held elsewhere, asks what every area at the top
 * lists, taken together. Nothing is copied down: what a place asks is read from the lists at each read (P6).
 */
final readonly class AreaRequirements
{
    /** The column a read of the rows adds: the row key of the area whose list the row is in. */
    private const string LISTED_BY = 'listed_by_area_id';

    /** The column a read of the rows adds where a chain is empty: true where the row's area is at the top and not retired. */
    private const string AT_THE_TOP = 'at_the_top';

    /**
     * @param  Requirements  $lists  Writes the list.
     */
    public function __construct(private Requirements $lists) {}

    /**
     * Write an area's list whole, in the order given, inside the caller's transaction and under the area's row
     * lock, which the caller holds, as {@see Requirements::write()} writes every holder's.
     *
     * @param  Area  $area  The area, saved and locked.
     * @param  list<RequirementToSet>  $requirements  The list, as {@see Requirements::checked()} answered it.
     */
    public function set(Area $area, array $requirements): void
    {
        $this->lists->write(RequirementHolderType::Area, $area->id, $requirements);
    }

    /**
     * What each of some places asks, by its chain, in one statement however many chains and whether a chain is
     * empty. For a chain with areas: the list of each of its areas, the nearest area first, each area's in its
     * order. For an empty chain: the list of every area at the top that is not retired, taken together, by the
     * area's row key, each area's in its order. In each answer an agreement is asked once and the ID check once,
     * from the nearest area that lists it (at the top, the lowest row key). Every type is answered; a caller
     * keeps to the types it asks.
     *
     * @param  list<AreaChain>  $chains  The chains, each nearest first.
     * @return array<int, list<AreaRequirement>> By the chain's index in the list given; empty for a place that asks nothing.
     */
    public function ofChains(array $chains): array
    {
        $answers = [];
        foreach ($this->rowsOfChains($chains, Requirement::query()->select('requirements.*')) as $index => $rows) {
            $answers[$index] = [];
            $seen = [];
            foreach ($rows as [$row, $areaKey]) {
                $identity = Requirements::identity($row->type->value, $row->document_id);
                if (! isset($seen[$identity])) {
                    $seen[$identity] = true;
                    $answers[$index][] = new AreaRequirement($row, $areaKey);
                }
            }
        }

        return $answers;
    }

    /**
     * The agreements a place asks (ACC-30, ACC-2 step 5), as {@see agreementsOfEach()} answers them for one
     * chain, so the door and the sessions read one list with one filter.
     *
     * @param  AreaChain  $chain  The place's chain, nearest first; empty for a place in no area.
     * @return list<Document> Empty where the place asks none.
     */
    public function agreementsAt(AreaChain $chain): array
    {
        return $this->agreementsOfEach([$chain])[0];
    }

    /**
     * The agreements each of some places asks (ACC-30, ACC-2 step 5, AGR-4), by its chain, as {@see ofChains()}
     * orders them: for a chain with areas, those its areas list, the nearest area first, each area's in its
     * order; for an empty chain, those every area at the top that is not retired lists, by the area's row key.
     * Each agreement once in a chain's answer. Only the rows of the type agreement are read, never the ID check,
     * and only a document that must be signed and is not retired is answered: a retired area keeps its list, and
     * nothing that can no longer be signed is asked from it. One statement however many chains, the documents
     * read joined to the rows.
     *
     * @param  list<AreaChain>  $chains  The chains, each nearest first; an empty one for a place in no area.
     * @return array<int, list<Document>> By the chain's index in the list given; empty for a place that asks none.
     */
    public function agreementsOfEach(array $chains): array
    {
        $query = Document::query()->select('documents.*')
            ->join('requirements', 'requirements.document_id', '=', 'documents.id')
            ->where('requirements.type', RequirementType::Agreement->value);
        $answers = [];
        foreach ($this->rowsOfChains($chains, $query) as $index => $rows) {
            $agreements = [];
            foreach ($rows as [$document]) {
                if ($document->mustBeSigned() && $document->retired_at === null) {
                    $agreements[$document->id] ??= $document;
                }
            }
            $answers[$index] = array_values($agreements);
        }

        return $answers;
    }

    /**
     * The rows of some places' lists, by the chain, in one statement however many chains and whether a chain
     * is empty, the one building of the areas {@see ofChains()} and {@see agreementsAt()} share: for a chain
     * with areas, the rows of each of its areas, the nearest area first; for an empty chain, the rows of every
     * area at the top that is not retired, by the area's row key; each area's in its order. No statement is
     * made where no chain has areas and none is empty.
     *
     * @template TRow of Requirement|Document
     *
     * @param  list<AreaChain>  $chains  The chains, each nearest first.
     * @param  Builder<TRow>  $query  A read of the requirements' table, or of a table joined to it, with its columns selected.
     * @return array<int, list<array{0: TRow, 1: int}>> By the chain's index: each row, with the row key of the area that lists it.
     */
    private function rowsOfChains(array $chains, Builder $query): array
    {
        $keys = [];
        $anyEmpty = false;
        foreach ($chains as $chain) {
            $anyEmpty = $anyEmpty || $chain->areas === [];
            foreach ($chain->areas as $area) {
                $keys[$area->id] = $area->id;
            }
        }
        $answers = array_fill_keys(array_keys($chains), []);
        if ($keys === [] && ! $anyEmpty) {
            return $answers;
        }
        $query->addSelect(['requirements.area_id as '.self::LISTED_BY])->where(static function (Builder $where) use ($keys, $anyEmpty): void {
            $where->whereIn('requirements.area_id', array_values($keys));
            if ($anyEmpty) {
                $where->orWhereIn('requirements.area_id', self::atTheTop());
            }
        });
        if ($anyEmpty) {
            // True where the row's area is at the top and not retired, null otherwise: no area record is read.
            $query->addSelect([self::AT_THE_TOP => Area::query()->selectRaw('true')->whereColumn('areas.id', 'requirements.area_id')->whereNull('areas.parent_id')->whereNull('areas.retired_at')]);
        }
        $byArea = [];
        $topKeys = [];
        /** @var list<TRow> $rows */
        $rows = $query->orderBy('requirements.area_id')->orderBy('requirements.position')->get()->all();
        foreach ($rows as $row) {
            $attributes = $row->getAttributes();
            $areaKey = (int) $attributes[self::LISTED_BY];
            if (($attributes[self::AT_THE_TOP] ?? null) === true) {
                $topKeys[$areaKey] = $areaKey;
            }
            unset($attributes[self::LISTED_BY], $attributes[self::AT_THE_TOP]);
            $row->setRawAttributes($attributes, true);
            $byArea[$areaKey][] = $row;
        }
        foreach ($chains as $index => $chain) {
            $areaKeys = $chain->areas === [] ? array_values($topKeys) : array_map(static fn (Area $area): int => $area->id, $chain->areas);
            foreach ($areaKeys as $areaKey) {
                foreach ($byArea[$areaKey] ?? [] as $row) {
                    $answers[$index][] = [$row, $areaKey];
                }
            }
        }

        return $answers;
    }

    /**
     * The first area not retired, by its name, whose list names an agreement; null where none does. Read under
     * the lock on the agreement its retirement or the clearing of its signing takes, which a write of a list that
     * names it waits on ({@see Requirements::checked()}), so a list written meanwhile counts.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     */
    public function firstRequiring(Document $agreement): ?Area
    {
        return Area::query()->whereNull('retired_at')
            ->whereIn('id', Requirement::query()->where('document_id', $agreement->id)->whereNotNull('area_id')->select('area_id'))
            ->orderBy('name')->orderBy('id')->first();
    }

    /**
     * The row keys of the areas at the top that are not retired.
     *
     * @return Builder<Area>
     */
    private static function atTheTop(): Builder
    {
        return Area::query()->select('areas.id')->whereNull('areas.parent_id')->whereNull('areas.retired_at');
    }
}
