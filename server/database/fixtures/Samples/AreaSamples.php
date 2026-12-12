<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Areas\Area;
use App\Services\Areas\AreaHours;
use App\Services\Areas\Areas;
use App\Services\EventCategories\EventCategories;
use App\Services\Events\EventAreas;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Database\Fixtures\AccessBenchFixture;

/**
 * The second chapter of the sample set: the areas events are held in and the categories of event. The
 * sample site and building, with the areas inside it, are the access bench's, made here where they are
 * not there yet; each area events are held in is found by its name among the sample's own areas,
 * wherever they now stand ({@see SampleAreas}), and one that is not there in use is made inside the
 * building. An area of the same name that is not the sample's is never read or built on. The retired area is made inside the site and retired once,
 * where no area of its name is there yet. Each category is found by its name among those in use,
 * and made where it is not there. An area the set gives hours is given them where it has none, and left
 * alone where it has some.
 */
final readonly class AreaSamples implements SampleChapter
{
    /**
     * @param  AccessBenchFixture  $bench  Makes the sample site, building and areas where they are not there yet.
     * @param  Areas  $areas  Makes the areas.
     * @param  SampleAreas  $sampleAreas  Finds the sample's own areas, wherever they now stand.
     * @param  EventAreas  $eventAreas  Each area as the events part reads it.
     * @param  EventCategories  $categories  The categories.
     * @param  AreaHours  $hours  The areas' hours.
     */
    public function __construct(
        private AccessBenchFixture $bench,
        private Areas $areas,
        private SampleAreas $sampleAreas,
        private EventAreas $eventAreas,
        private EventCategories $categories,
        private AreaHours $hours,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'areas';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'areas and categories';
    }

    /**
     * Find or make every area events are held in, and every category.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $this->bench->places();
        foreach (SampleSetWords::AREA_HOURS as $name => $periods) {
            $area = $this->inUse($name) ?? throw new \LogicException("The sample area {$name} is not there.");
            if (! isset($this->hours->ofAreas([$area->id])[$area->id])) {
                self::accepted($this->hours->set($area, SampleHours::of($periods)));
            }
        }
        $made = 0;
        foreach (SampleSetWords::EVENT_AREAS as $key => $name) {
            $area = $this->inUse($name);
            if ($area === null) {
                // The building is made inside the site, and every other area inside the building.
                $area = $name === SampleSetWords::BUILDING ? $this->parent($name) : self::accepted($this->areas->create($name, $this->parent(SampleSetWords::BUILDING), null));
                $made++;
            }
            $context->areas[$key] = $this->eventAreas->find($area->public_id) ?? throw new \LogicException('A sample area is not on record.');
        }
        if ($this->sampleAreas->named(SampleSetWords::RETIRED_AREA) === null) {
            $retired = self::accepted($this->areas->create(SampleSetWords::RETIRED_AREA, $this->parent(SampleSetWords::SITE), null));
            self::accepted($this->areas->retire($retired));
            $made++;
        }
        $categories = [];
        foreach (self::every(fn (PageRequest $page): Page|Refusal => $this->categories->inUse($page)) as $category) {
            $categories[$category->name] = $category;
        }
        foreach (SampleSetWords::CATEGORIES as $key => $name) {
            $category = $categories[$name] ?? null;
            if ($category === null) {
                $category = $this->categories->create($name);
                $made++;
            }
            $context->categories[$key] = EventCategories::getDetails($category);
        }

        return $made;
    }

    /**
     * The chapter does nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * The chapter adds nothing later.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Every item of a paged list.
     *
     * @template TItem
     *
     * @param  \Closure(PageRequest): (Page<TItem>|Refusal)  $page  Reads one page.
     * @return list<TItem>
     *
     * @throws \LogicException When the list refuses its own cursor.
     */
    public static function every(\Closure $page): array
    {
        $items = [];
        $cursor = null;
        do {
            $read = $page(new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT));
            if ($read instanceof Refusal) {
                throw new \LogicException('A list refused its own cursor.');
            }
            array_push($items, ...$read->items);
            $cursor = $read->nextCursor;
        } while ($cursor !== null);

        return $items;
    }

    /**
     * The sample area of a name, wherever it now stands, where it is not retired; null for none.
     *
     * @param  string  $name  The name.
     */
    private function inUse(string $name): ?Area
    {
        $area = $this->sampleAreas->named($name);

        return $area?->retired_at === null ? $area : null;
    }

    /**
     * The sample site or building that another area is made inside, taken for update: made where it is
     * not there, as a load over an older one finds it, the site at its address and the building inside
     * the site.
     *
     * @param  string  $name  The site's name or the building's.
     */
    private function parent(string $name): Area
    {
        $area = $this->inUse($name);
        if ($area === null) {
            $area = $name === SampleSetWords::SITE
                ? self::accepted($this->areas->create($name, null, AccessBenchFixture::siteAddress()))
                : self::accepted($this->areas->create($name, $this->parent(SampleSetWords::SITE), null));
        }

        return $this->areas->inUseForUpdate($area->public_id) ?? throw new \LogicException("The sample area {$name} is not in use.");
    }

    /**
     * What the areas' service answered, where it did not refuse.
     *
     * @param  Area|Refusal  $result  The answer.
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(Area|Refusal $result): Area
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample area was refused: {$result->devMessage}");
        }

        return $result;
    }
}
