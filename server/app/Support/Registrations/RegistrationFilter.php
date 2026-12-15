<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Registrations\RegistrationSort;

/**
 * Which registrations a list holds and in what order (docs/design.md POR-8, ADM-1, ADM-2): one person's,
 * or one session's, every one, canceled ones included.
 */
final readonly class RegistrationFilter
{
    /**
     * @param  ?int  $personKey  The row key of the person registered; null for anyone.
     * @param  ?int  $sessionKey  The row key of the session; null for any.
     * @param  ?RegistrationSort  $sort  The order; by the row alone, the oldest first, when null.
     */
    public function __construct(
        public ?int $personKey = null,
        public ?int $sessionKey = null,
        public ?RegistrationSort $sort = null,
    ) {}
}
