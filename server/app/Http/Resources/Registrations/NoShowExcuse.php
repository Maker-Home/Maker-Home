<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Registrations\Registration;

/**
 * Why an admin excused a registration that is a no-show, and who did (docs/design.md EVT-21).
 */
final readonly class NoShowExcuse
{
    /**
     * @param  string  $reason  Why, in the admin's words.
     * @param  ?PersonSummary  $excusedBy  The admin who excused it; null where they are no longer on file, or the caller may not see that admin's name.
     */
    public function __construct(
        public string $reason,
        public ?PersonSummary $excusedBy,
    ) {}

    /**
     * Why an admin excused a no-show, and who did; null where it is not excused.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<int, Person>  $people  People by row key, the admin who excused it among them where they are on file.
     */
    public static function of(Registration $registration, array $people): ?self
    {
        $reason = $registration->no_show_excuse_reason;
        if ($registration->no_show_excused_at === null || $reason === null) {
            return null;
        }
        $by = $registration->no_show_excused_by_person_id === null ? null : ($people[$registration->no_show_excused_by_person_id] ?? null);

        return new self($reason, $by === null ? null : PersonSummary::of($by));
    }
}
