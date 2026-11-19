<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Roles\PersonSummary;

/**
 * Why an admin excused a registration that is a no-show, and who did (docs/design.md EVT-21).
 */
final readonly class NoShowExcuse
{
    /**
     * @param  string  $reason  Why, in the admin's words.
     * @param  ?PersonSummary  $excusedBy  The admin who excused it; null where they are no longer on file.
     */
    public function __construct(
        public string $reason,
        public ?PersonSummary $excusedBy,
    ) {}
}
