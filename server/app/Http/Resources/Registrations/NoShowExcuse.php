<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * Why an admin excused a registration that is a no-show, and who did (docs/design.md EVT-21).
 */
final readonly class NoShowExcuse
{
    /**
     * @param  string  $reason  Why, in the admin's words.
     * @param  ?PersonSummary  $excusedBy  The admin who excused it; null where they are no longer on file, or the caller may not see that admin's name, and where a key excused it.
     * @param  ?PublicId  $excusedByIntegrationKeyId  The integration key that excused it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public string $reason,
        public ?PersonSummary $excusedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $excusedByIntegrationKeyId = null,
    ) {}

    /**
     * Why an admin excused a no-show, and who did; null where it is not excused.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<int, Person>  $people  People by row key, the admin who excused it among them where they are on file.
     * @param  array<int, string>  $keys  The public ids of integration keys by row key, the key that excused it among them where one did.
     */
    public static function of(Registration $registration, array $people, array $keys): ?self
    {
        $reason = $registration->no_show_excuse_reason;
        if ($registration->no_show_excused_at === null || $reason === null) {
            return null;
        }
        $by = $registration->no_show_excused_by_person_id === null ? null : ($people[$registration->no_show_excused_by_person_id] ?? null);

        $keyId = $registration->no_show_excused_by_integration_key_id === null ? null : ($keys[$registration->no_show_excused_by_integration_key_id] ?? null);

        $parsed = $keyId === null ? null : PublicId::fromText($keyId);

        return new self($reason, $by === null ? null : PersonSummary::of($by), $parsed instanceof PublicId ? $parsed : null);
    }
}
