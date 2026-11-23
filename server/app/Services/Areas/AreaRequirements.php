<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\Requirements\RequirementHolderType;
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
 * in no area, a tool or hardware placed nowhere or an event held elsewhere, asks what every area at the top
 * lists, taken together. Nothing is copied down: what a place asks is read from the lists at each read (P6).
 */
final readonly class AreaRequirements
{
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
        $query = Requirement::query()->select('requirements.*')->where(static function (Builder $where) use ($keys, $anyEmpty): void {
            $where->whereIn('area_id', array_values($keys));
            if ($anyEmpty) {
                $where->orWhereIn('area_id', self::atTheTop());
            }
        });
        if ($anyEmpty) {
            // True where the row's area is at the top and not retired, null otherwise: no area record is read.
            $query->addSelect(['at_the_top' => Area::query()->selectRaw('true')->whereColumn('areas.id', 'requirements.area_id')->whereNull('areas.parent_id')->whereNull('areas.retired_at')]);
        }
        $byArea = [];
        $topKeys = [];
        foreach ($query->orderBy('area_id')->orderBy('position')->get() as $row) {
            $attributes = $row->getAttributes();
            if (array_key_exists('at_the_top', $attributes)) {
                if ($attributes['at_the_top'] === true) {
                    $topKeys[(int) $row->area_id] = (int) $row->area_id;
                }
                unset($attributes['at_the_top']);
                $row->setRawAttributes($attributes, true);
            }
            $byArea[(int) $row->area_id][] = $row;
        }
        foreach ($chains as $index => $chain) {
            $areaKeys = $chain->areas === [] ? array_values($topKeys) : array_map(static fn (Area $area): int => $area->id, $chain->areas);
            $seen = [];
            foreach ($areaKeys as $areaKey) {
                foreach ($byArea[$areaKey] ?? [] as $row) {
                    $identity = Requirements::identity($row->type->value, $row->document_id);
                    if (! isset($seen[$identity])) {
                        $seen[$identity] = true;
                        $answers[$index][] = new AreaRequirement($row, $areaKey);
                    }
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
