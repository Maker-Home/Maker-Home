<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventPlaceType;
use App\Http\Resources\People\PostalAddress;
use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * Where an event is, as the API gives it (docs/design.md EVT-29, EVT-25, D305): an area of the
 * organization, by its id and name, with the address in force there, online, or a place elsewhere in one
 * line of words, which a client shows as plain text. An online event's link is never here: admins read it
 * on the managed event alone.
 */
final readonly class CalendarPlace
{
    /**
     * @param  EventPlaceType  $type  Which of the three.
     * @param  ?Reference  $area  The area, for an area; null otherwise.
     * @param  ?PostalAddress  $address  The area's address: its own, or the nearest area above that has one, as the area's own read works it out. Null for a place that is no area, or where no area of the chain has one. Derived.
     * @param  ?string  $words  The words, for a place elsewhere; null otherwise.
     */
    public function __construct(
        public EventPlaceType $type,
        #[References('area')] public ?Reference $area,
        public ?PostalAddress $address,
        public ?string $words,
    ) {}
}
