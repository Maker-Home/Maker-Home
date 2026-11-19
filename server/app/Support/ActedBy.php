<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;

/**
 * Who did an act that a record keeps (docs/design.md API-22, AUD-1): a person, an integration key that
 * called alone, or nobody, the system's own act. A service that records who did something takes this in
 * place of a person, and writes the pair of columns that keep it through
 * {@see KeyColumns::columns()}: `<verb>_by_person_id` for a person and
 * `<verb>_by_integration_key_id` for a key, neither for the system (docs/codingStandards.md, Declaring an
 * operation). It is made from the caller in one place, {@see ActedByCaller}.
 */
final readonly class ActedBy
{
    /**
     * @param  ?Person  $person  The person, for a person's act.
     * @param  ?IntegrationKey  $key  The key, for a key's act.
     */
    private function __construct(
        public ?Person $person,
        public ?IntegrationKey $key,
    ) {}

    /**
     * A person's act.
     *
     * @param  Person  $person  The person.
     */
    public static function person(Person $person): self
    {
        return new self($person, null);
    }

    /**
     * The act of an integration key that called alone.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public static function key(IntegrationKey $key): self
    {
        return new self(null, $key);
    }

    /**
     * The system's own act: nobody.
     */
    public static function system(): self
    {
        return new self(null, null);
    }

    /**
     * A person's act, or the system's where there is no person.
     *
     * @param  ?Person  $person  The person, or null for the system.
     */
    public static function personOrSystem(?Person $person): self
    {
        return new self($person, null);
    }

    /**
     * Whether a key did it.
     */
    public function isKey(): bool
    {
        return $this->key !== null;
    }

    /**
     * Whether nobody did it: the system.
     */
    public function isSystem(): bool
    {
        return $this->person === null && $this->key === null;
    }

    /**
     * Whether this person did it.
     *
     * @param  Person  $person  The person asked about.
     */
    public function isPerson(Person $person): bool
    {
        return $this->person !== null && $this->person->id === $person->id;
    }
}
