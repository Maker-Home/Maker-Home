<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionListings;

use App\Enums\Sessions\ProgramType;
use App\Support\Contract\Example;

/**
 * Whether a place posts the sessions of each type of program by default (EVT-38, EVT-1):
 * where whoever manages a session chose nothing for the place, a session of a class is posted there as
 * `class` says and one of an event as `event` says. A place an admin never set posts both.
 */
#[Example(['class' => true, 'event' => true])]
final readonly class SessionPublisherDefaults
{
    /**
     * @param  bool  $class  Whether a session of a class is posted there by default.
     * @param  bool  $event  Whether a session of an event is posted there by default.
     */
    public function __construct(
        public bool $class,
        public bool $event,
    ) {}

    /**
     * The answer for a place's defaults by type.
     *
     * @param  array<value-of<ProgramType>, bool>  $defaults  Whether it posts each type, by the type's value.
     */
    public static function of(array $defaults): self
    {
        return new self($defaults[ProgramType::ClassProgram->value] ?? true, $defaults[ProgramType::EventProgram->value] ?? true);
    }
}
