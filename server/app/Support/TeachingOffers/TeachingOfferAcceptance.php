<?php

declare(strict_types=1);

namespace App\Support\TeachingOffers;

use App\Support\Sessions\BookedAreaInput;

/**
 * How an admin accepts an offer to teach (docs/design.md EVT-18, EVT-25): for an offer for a program, the
 * start chosen for the class made of it, its end, the areas it is held in and whether a double booking of
 * one is saved all the same; for an offer for a class, nothing.
 */
final readonly class TeachingOfferAcceptance
{
    /**
     * @param  list<string>  $sent  The names of the fields sent.
     * @param  ?\DateTimeImmutable  $startsAt  The start of the class; null where none was sent.
     * @param  ?\DateTimeImmutable  $endsAt  Its end; null for the start and the program's length.
     * @param  ?list<BookedAreaInput>  $areas  The areas it books; null for no place yet.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it names is held.
     */
    public function __construct(
        public array $sent,
        public ?\DateTimeImmutable $startsAt,
        public ?\DateTimeImmutable $endsAt,
        public ?array $areas,
        public bool $allowDoubleBooking,
    ) {}
}
