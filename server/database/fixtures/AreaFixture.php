<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Models\Areas\Area;
use App\Services\Areas\Areas;
use App\Services\EventGround\EventAreas;
use App\Support\EventGround\AreaFacts;
use App\Support\People\PostalAddress;
use App\Support\Refusal;

/**
 * Areas for tests (docs/codingStandards.md, Tests), made through the areas part's service as an
 * operation would make them, never by writing rows, and answered as the events part reads them.
 *
 * An area's name is a placeholder with a random tail, so what one test makes never meets what another
 * made, and no name of a real place is written here. The caller sets who is acting.
 */
final readonly class AreaFixture
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  EventAreas  $eventAreas  Each area as the events part reads it.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private Areas $areas,
        private EventAreas $eventAreas,
        private RandomSource $random,
    ) {}

    /**
     * An area that is not retired.
     *
     * @param  string  $stem  The start of its name: a placeholder, never a real place's.
     * @param  ?AreaFacts  $inside  The area it sits inside; null for none.
     * @param  ?PostalAddress  $address  Its own address; null for none.
     */
    public function area(string $stem = 'Area one', ?AreaFacts $inside = null, ?PostalAddress $address = null): AreaFacts
    {
        $parent = $inside === null ? null : ($this->areas->inUseForUpdate($inside->id) ?? throw new \LogicException('The area it goes inside is retired.'));

        return $this->facts(self::accepted($this->areas->create($stem.' '.bin2hex($this->random->bytes(4)), $parent, $address)));
    }

    /**
     * An area made and then retired.
     *
     * @param  string  $stem  The start of its name.
     */
    public function retiredArea(string $stem = 'Area one'): AreaFacts
    {
        return $this->retire($this->area($stem));
    }

    /**
     * Retire an area this fixture made.
     *
     * @param  AreaFacts  $area  The area.
     *
     * @throws \LogicException When the area is not on record, or its retiring is refused.
     */
    public function retire(AreaFacts $area): AreaFacts
    {
        $record = $this->areas->record($area->id) ?? throw new \LogicException('The area is not on record.');

        return $this->facts(self::accepted($this->areas->retire($record)));
    }

    /**
     * An area's facts as the events part reads them.
     *
     * @param  Area  $area  The area, saved.
     *
     * @throws \LogicException When it is not on record.
     */
    private function facts(Area $area): AreaFacts
    {
        return $this->eventAreas->find($area->public_id) ?? throw new \LogicException('The area is not on record.');
    }

    /**
     * What the areas' service answered, where it did not refuse.
     *
     * @param  Area|Refusal  $answer  The answer.
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(Area|Refusal $answer): Area
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("An area was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
