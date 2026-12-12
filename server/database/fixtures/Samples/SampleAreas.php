<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Areas\Area;
use App\Services\Audit\AuditReader;

/**
 * The sample set's own areas: the sample site, the first area named {@see SampleSetWords::SITE} that is at
 * the top or was made at the top, and every area inside it, or made inside an area of it, at any level.
 * An area made inside the site's areas stays the sample's wherever it is moved later, with what is inside
 * it, so a load after an admin moved the sample building under an area of their own finds it there. An area
 * of the same name that an admin or a test made elsewhere is never taken for the sample's. Of the sample
 * areas of a name, the first in use is taken, and the first retired only where none is in use, so a load
 * after one was retired takes, or makes, one in use. Each read takes a fixed number of statements, however
 * many areas there are.
 */
final readonly class SampleAreas
{
    /** The field of an area's making that names the area it was made inside. */
    private const string PARENT_FIELD = 'parentId';

    /**
     * @param  AuditReader  $trail  Which area each area was made inside.
     */
    public function __construct(
        private AuditReader $trail,
    ) {}

    /**
     * The sample site: the first area by id of the site's name that is at the top or was made at the top,
     * retired or not; null where there is none.
     */
    public function site(): ?Area
    {
        $named = (new Area)->newQuery()->where('name', SampleSetWords::SITE)->orderBy('id')->get()->all();
        $inside = $this->trail->referredWhenMade((new Area)->getAuditRecordType(), self::PARENT_FIELD, array_values(array_map(static fn (Area $area): string => $area->public_id, array_filter($named, static fn (Area $area): bool => $area->parent_id !== null))));
        foreach ($named as $area) {
            if ($area->parent_id === null || ! isset($inside[$area->public_id])) {
                return $area;
            }
        }

        return null;
    }

    /**
     * The sample area of a name, wherever it now stands: of the site and the areas inside it, or made
     * inside one of them, at any level, the first by id in use, else the first by id retired; null where
     * there is no site or no such area.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?Area
    {
        $site = $this->site();
        if ($site === null) {
            return null;
        }

        return (new Area)->newQuery()->where('name', $name)->whereIn('id', $this->within($site))
            ->orderByRaw('retired_at IS NOT NULL')->orderBy('id')->first();
    }

    /**
     * The ids of the site and of every area inside it now, or made inside one of its areas, at any level.
     *
     * @param  Area  $site  The sample site.
     * @return list<int>
     */
    private function within(Area $site): array
    {
        $areas = (new Area)->newQuery()->get(['id', 'public_id', 'parent_id'])->all();
        $made = $this->trail->referredWhenMade((new Area)->getAuditRecordType(), self::PARENT_FIELD, array_values(array_map(static fn (Area $area): string => $area->public_id, $areas)));
        $ids = [];
        foreach ($areas as $area) {
            $ids[$area->public_id] = $area->id;
        }
        $children = [];
        foreach ($areas as $area) {
            if ($area->parent_id !== null) {
                $children[$area->parent_id][] = $area->id;
            }
            $madeIn = $ids[$made[$area->public_id] ?? ''] ?? null;
            if ($madeIn !== null) {
                $children[$madeIn][] = $area->id;
            }
        }
        $found = [$site->id => true];
        $next = [$site->id];
        while ($next !== []) {
            $id = array_pop($next);
            foreach ($children[$id] ?? [] as $child) {
                if (! isset($found[$child])) {
                    $found[$child] = true;
                    $next[] = $child;
                }
            }
        }

        return array_keys($found);
    }
}
