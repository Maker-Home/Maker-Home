<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventPlaceKind;

/**
 * Where an event is (docs/design.md EVT-29; decision 26 of the plan): a room, by its row's key, online at a
 * link, or elsewhere in one line of words. Only a room is held.
 */
final readonly class EventPlace
{
    /**
     * @param  EventPlaceKind  $kind  Which of the three.
     * @param  ?int  $roomKey  The room's row key, for a room.
     * @param  ?string  $onlineLink  The link, for an online event.
     * @param  ?string  $words  The words, for a place elsewhere.
     *
     * @throws \InvalidArgumentException When the facts do not fit the kind.
     */
    public function __construct(
        public EventPlaceKind $kind,
        public ?int $roomKey = null,
        public ?string $onlineLink = null,
        public ?string $words = null,
    ) {
        $fits = match ($kind) {
            EventPlaceKind::Room => $roomKey !== null && $onlineLink === null && $words === null,
            EventPlaceKind::Online => $roomKey === null && $onlineLink !== null && $words === null,
            EventPlaceKind::Elsewhere => $roomKey === null && $onlineLink === null && $words !== null,
        };
        if (! $fits) {
            throw new \InvalidArgumentException('A place holds the one fact its kind names.');
        }
    }

    /**
     * Whether it is the same place as another.
     *
     * @param  ?self  $other  The other; null for none.
     */
    public function sameAs(?self $other): bool
    {
        return $other !== null && $this->kind === $other->kind && $this->roomKey === $other->roomKey && $this->onlineLink === $other->onlineLink && $this->words === $other->words;
    }
}
