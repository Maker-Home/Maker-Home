<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Areas\Area;

/**
 * The sample set's own areas: the sample site, the first area at the top named {@see SampleSetWords::SITE},
 * and every area inside it. Each sample area is found by its name under that site and nowhere else, so an
 * area of the same name that an admin or a test made outside it is never taken for the sample's. Each read
 * takes a fixed number of statements, however many areas share the name.
 */
final readonly class SampleAreas
{
    /**
     * The sample site: the first area by id with no area above it and the site's name, retired or not;
     * null where there is none.
     */
    public function site(): ?Area
    {
        return (new Area)->newQuery()->whereNull('parent_id')->where('name', SampleSetWords::SITE)->orderBy('id')->first();
    }

    /**
     * The first area by id of a name, retired or not, whose chain begins at the sample site: the site
     * itself, or an area inside it at any level; null where there is no site or no such area. The areas
     * inside the site are read in the same statement, however deep they sit.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?Area
    {
        $site = $this->site();
        if ($site === null) {
            return null;
        }

        return (new Area)->newQuery()->where('name', $name)->whereRaw(
            'areas.id IN (WITH RECURSIVE down(id) AS (SELECT CAST(? AS bigint) UNION SELECT a.id FROM areas a JOIN down ON a.parent_id = down.id) SELECT id FROM down)',
            [$site->id],
        )->orderBy('id')->first();
    }
}
