<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventPlaceType;

/**
 * Where an event is (docs/design.md EVT-25, EVT-29, D305; decision 26 of the plan): in areas, online at a
 * link, or elsewhere in one line of words. Only an area is held, and the areas are its meetings'
 * ({@see MeetingArea}), so a place in areas carries no fact of its own.
 */
final readonly class EventPlace
{
    /**
     * @param  EventPlaceType  $type  Which of the three.
     * @param  ?string  $onlineLink  The link, for an online event.
     * @param  ?string  $words  The words, for a place elsewhere.
     *
     * @throws \InvalidArgumentException When the facts do not fit the type.
     */
    public function __construct(
        public EventPlaceType $type,
        public ?string $onlineLink = null,
        public ?string $words = null,
    ) {
        $fits = match ($type) {
            EventPlaceType::Area => $onlineLink === null && $words === null,
            EventPlaceType::Online => $onlineLink !== null && $words === null,
            EventPlaceType::Elsewhere => $onlineLink === null && $words !== null,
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
        return $other !== null && $this->type === $other->type && $this->onlineLink === $other->onlineLink && $this->words === $other->words;
    }
}
