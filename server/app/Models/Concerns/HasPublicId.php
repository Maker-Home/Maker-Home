<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\Audit\AuditedConnection;
use App\Support\Audit\AuditPathViolation;
use App\Support\PublicId;

/**
 * A record's public id (docs/design.md SEC-10): the random id of {@see PublicId::LENGTH} characters in
 * `public_id`, made from the system's random source when the record is first saved, through Laravel's own
 * unique-id step of the insert. The table's unique index on `public_id` is the guard against a repeat: a
 * draw that a row already carries fails that one save, which the person repeats. It is the route key, so a path id finds the record by it. The row key is hidden from the
 * model's arrays and never leaves the server.
 *
 * The id is made through the guarded connection the record is saved on, which carries the generator.
 */
trait HasPublicId
{
    /**
     * Hide the row key from the model's arrays and JSON.
     */
    public function initializeHasPublicId(): void
    {
        $this->makeHidden($this->getKeyName());
    }

    /**
     * Every record has a column that gets a unique id at its first save.
     */
    #[\Override]
    public function usesUniqueIds(): bool
    {
        return true;
    }

    /**
     * The column that gets it.
     *
     * @return list<string>
     */
    #[\Override]
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * A new public id, from the system's random source.
     *
     * @throws AuditPathViolation When the model is not on the guarded connection.
     */
    #[\Override]
    public function newUniqueId(): string
    {
        $connection = $this->getConnection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('A record is saved only on the guarded PostgreSQL connection.');
        }

        return $connection->recordServices()->publicIds->next()->value;
    }

    /**
     * Paths name a record by its public id.
     */
    #[\Override]
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * The record's public id.
     *
     * @throws \LogicException When the record has not been saved, so has none yet.
     */
    public function publicId(): PublicId
    {
        $value = $this->getAttribute('public_id');
        $id = is_string($value) ? PublicId::fromText($value) : null;
        if (! $id instanceof PublicId) {
            throw new \LogicException('The record has no public id until it is first saved.');
        }

        return $id;
    }
}
