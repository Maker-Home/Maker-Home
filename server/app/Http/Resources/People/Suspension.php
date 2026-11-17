<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\People\Suspension as SuspensionRecord;

/**
 * The suspension of a person that holds now, as the API gives it (docs/design.md MEM-10).
 */
final readonly class Suspension
{
    /**
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $suspendedAt  When it took effect.
     * @param  ?PersonSummary  $suspendedBy  Who suspended the person; null where the caller may not see their name, or there is none.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $suspendedAt,
        public ?PersonSummary $suspendedBy,
    ) {}

    /**
     * The answer for a suspension, or null for none.
     *
     * @param  ?SuspensionRecord  $suspension  The suspension.
     * @param  ?Person  $by  Who made it; null where there is none.
     */
    public static function of(?SuspensionRecord $suspension, ?Person $by): ?self
    {
        return $suspension === null ? null : new self($suspension->reason, $suspension->starts_at, $by === null ? null : PersonSummary::of($by));
    }
}
