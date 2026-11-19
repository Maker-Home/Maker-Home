<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Models\People\Person;
use App\Support\ActedBy;

/**
 * The person answerable for an act (docs/design.md API-22, PRM-12): the person who did it, or the maker of
 * the integration key that did it, read where they were merged into another record (MEM-14), since a key
 * acts within its maker's authority. Where a person is refused an act on their own record (their own
 * roles, their own second factor, their own sign-in address, their own identity check), a key is refused
 * that act on its maker's. None for the system's own act, and none for a key whose maker is gone.
 */
final readonly class ResponsiblePerson
{
    /**
     * @param  IntegrationKeyService  $keys  Reads a key's maker.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * The person answerable for an act.
     *
     * @param  ActedBy  $by  Who acts.
     * @return ?Person The person, the key's maker, or null for the system or a key whose maker is gone.
     */
    public function of(ActedBy $by): ?Person
    {
        if ($by->person !== null) {
            return $by->person;
        }
        if ($by->key === null) {
            return null;
        }

        return $this->keys->makersOf([$by->key])[$by->key->id] ?? null;
    }

    /**
     * Whether a person is the one answerable for an act: the person who did it, or the maker of the key.
     *
     * @param  ActedBy  $by  Who acts.
     * @param  int  $personKey  The row key of the person whose record is acted on.
     */
    public function is(ActedBy $by, int $personKey): bool
    {
        return $this->of($by)?->id === $personKey;
    }
}
