<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventPlaceType;

/**
 * Where an event is (docs/design.md EVT-29, D305; decision 26 of the plan): an area, by its row's key,
 * online at a link, or elsewhere in one line of words. Only an area is held.
 */
final readonly class EventPlace
{
    /**
     * @param  EventPlaceType  $type  Which of the three.
     * @param  ?int  $areaKey  The area's row key, for an area.
     * @param  ?string  $onlineLink  The link, for an online event.
     * @param  ?string  $words  The words, for a place elsewhere.
     *
     * @throws \InvalidArgumentException When the facts do not fit the type.
     */
    public function __construct(
        public EventPlaceType $type,
        public ?int $areaKey = null,
        public ?string $onlineLink = null,
        public ?string $words = null,
    ) {
        $fits = match ($type) {
            EventPlaceType::Area => $areaKey !== null && $onlineLink === null && $words === null,
            EventPlaceType::Online => $areaKey === null && $onlineLink !== null && $words === null,
            EventPlaceType::Elsewhere => $areaKey === null && $onlineLink === null && $words !== null,
        };
        if (! $fits) {
            throw new \InvalidArgumentException('A place holds the one fact its type names.');
        }
    }

    /**
     * Whether it is the same place as another.
     *
     * @param  ?self  $other  The other; null for none.
     */
    public function sameAs(?self $other): bool
    {
        return $other !== null && $this->type === $other->type && $this->areaKey === $other->areaKey && $this->onlineLink === $other->onlineLink && $this->words === $other->words;
    }
}
