<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Models\Areas\Area;
use App\Services\Areas\Areas;
use App\Services\Sessions\SessionAreas;
use App\Support\People\PostalAddress;
use App\Support\Refusal;
use App\Support\Sessions\AreaDetails;
use Carbon\CarbonImmutable;

/**
 * Areas for tests (docs/codingStandards.md, Tests), made through the areas part's service as an
 * operation would make them, never by writing rows, and answered as the events part reads them; the one
 * exception is an area retired with what still names it left on it ({@see retireStillNamed()}).
 *
 * An area's name is a placeholder with a random tail, so what one test makes never meets what another
 * made, and no name of a real place is written here. The caller sets who is acting.
 */
final readonly class AreaFixture
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  SessionAreas  $sessionAreas  Each area as the events part reads it.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private Areas $areas,
        private SessionAreas $sessionAreas,
        private RandomSource $random,
    ) {}

    /**
     * An area that is not retired.
     *
     * @param  string  $stem  The start of its name: a placeholder, never a real place's.
     * @param  ?AreaDetails  $inside  The area it sits inside; null for none.
     * @param  ?PostalAddress  $address  Its own address; null for none.
     */
    public function area(string $stem = 'Area one', ?AreaDetails $inside = null, ?PostalAddress $address = null): AreaDetails
    {
        $parent = $inside === null ? null : ($this->areas->inUseForUpdate($inside->id) ?? throw new \LogicException('The area it goes inside is retired.'));

        return $this->getDetails(self::accepted($this->areas->create($stem.' '.bin2hex($this->random->bytes(4)), $parent, $address)));
    }

    /**
     * An area made and then retired.
     *
     * @param  string  $stem  The start of its name.
     */
    public function retiredArea(string $stem = 'Area one'): AreaDetails
    {
        return $this->retire($this->area($stem));
    }

    /**
     * Retire an area this fixture made.
     *
     * @param  AreaDetails  $area  The area.
     *
     * @throws \LogicException When the area is not on record, or its retiring is refused.
     */
    public function retire(AreaDetails $area): AreaDetails
    {
        $record = $this->areas->record($area->id) ?? throw new \LogicException('The area is not on record.');

        return $this->getDetails(self::accepted($this->areas->retire($record)));
    }

    /**
     * Retire an area this fixture made and leave on it what still names it: the coming sessions held in it,
     * the access that opens it and the certifications that belong to it, as an area retired before retiring
     * moved them, or one a past session names, is left. Retiring through the service moves them, or refuses
     * without an area to take them (ACC-29), so this marks the area itself, through its model and the
     * audit path, for a test of how a reader treats a retired area that a record still names.
     *
     * @param  AreaDetails  $area  The area.
     *
     * @throws \LogicException When the area is not on record.
     */
    public function retireStillNamed(AreaDetails $area): AreaDetails
    {
        $record = $this->areas->record($area->id) ?? throw new \LogicException('The area is not on record.');
        $record->getConnection()->transaction(static function () use ($record): void {
            $record->retired_at = CarbonImmutable::now()->utc();
            $record->save();
        });

        return $this->getDetails($record);
    }

    /**
     * An area's facts as the events part reads them.
     *
     * @param  Area  $area  The area, saved.
     *
     * @throws \LogicException When it is not on record.
     */
    private function getDetails(Area $area): AreaDetails
    {
        return $this->sessionAreas->find($area->public_id) ?? throw new \LogicException('The area is not on record.');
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
            throw new \LogicException("An area was refused: {$result->devMessage}");
        }

        return $result;
    }
}
