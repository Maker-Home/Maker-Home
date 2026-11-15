<?php

declare(strict_types=1);

namespace App\Support\Registrations;

/**
 * Which registrations a list holds (docs/design.md POR-8, ADM-1): one person's, or one event's, every one,
 * canceled ones included.
 */
final readonly class RegistrationFilter
{
    /**
     * @param  ?int  $personKey  The row key of the person registered; null for anyone.
     * @param  ?int  $eventKey  The row key of the event; null for any.
     */
    public function __construct(
        public ?int $personKey = null,
        public ?int $eventKey = null,
    ) {}
}
