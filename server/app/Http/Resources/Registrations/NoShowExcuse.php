<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * Why an admin excused a registration that is a no-show, and who did (EVT-21).
 */
#[Example(['reason' => 'Car trouble on the way; called ahead.'])]
final readonly class NoShowExcuse
{
    /**
     * @param  string  $reason  Why, in the admin's words.
     * @param  ?Reference  $excusedBy  The admin who excused it; null where they are not on file, where the caller may not see that admin's name, and where a key excused it.
     * @param  ?Reference  $excusedByIntegrationKey  The integration key that excused it, where a key did; null otherwise.
     */
    public function __construct(
        public string $reason,
        #[References('person')] public ?Reference $excusedBy,
        #[References('integrationKey')] public ?Reference $excusedByIntegrationKey = null,
    ) {}

    /**
     * Why an admin excused a no-show, and who did; null where it is not excused.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<int, Person>  $people  People by row key, the admin who excused it among them where they are on file.
     * @param  array<int, Reference>  $keys  The references to integration keys by row key, the key that excused it among them where one did.
     */
    public static function of(Registration $registration, array $people, array $keys): ?self
    {
        $reason = $registration->no_show_excuse_reason;
        if ($registration->no_show_excused_at === null || $reason === null) {
            return null;
        }
        $by = $registration->no_show_excused_by_person_id === null ? null : ($people[$registration->no_show_excused_by_person_id] ?? null);

        $key = $registration->no_show_excused_by_integration_key_id === null ? null : ($keys[$registration->no_show_excused_by_integration_key_id] ?? null);

        return new self($reason, $by === null ? null : Reference::of($by), $key);
    }
}
