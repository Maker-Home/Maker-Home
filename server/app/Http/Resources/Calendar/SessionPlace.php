<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\People\PostalAddress;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * Where a session is, as the API gives it (EVT-29, EVT-25): an area of the
 * organization, by its id and name, with the address in force there, online, or a place elsewhere in one
 * line of words, which a client shows as plain text. An online session's link is never here: admins read it
 * on the managed session alone.
 */
#[Example(['type' => 'area', 'words' => null])]
final readonly class SessionPlace
{
    /**
     * @param  SessionPlaceType  $type  Which of the three.
     * @param  ?Reference  $area  The area, for an area; null otherwise.
     * @param  ?PostalAddress  $address  The area's address: its own, or the nearest area above that has one, as the area's own read works it out. Null for a place that is no area, or where no area of the chain has one. Derived.
     * @param  ?string  $words  The words, for a place elsewhere; null otherwise.
     */
    public function __construct(
        public SessionPlaceType $type,
        #[References('area')] public ?Reference $area,
        public ?PostalAddress $address,
        public ?string $words,
    ) {}
}
