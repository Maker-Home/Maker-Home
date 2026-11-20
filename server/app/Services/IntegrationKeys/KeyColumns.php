<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Enums\Catalogue\RefusalCode;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether the columns that keep a key as who did an act are there yet (docs/design.md
 * API-22; docs/codingStandards.md, Code survives a pending migration), and keeps each answer once it is
 * yes: a migration is never taken back, so a column stays. Until the migration that adds a column has run,
 * a key's act that would write it is refused as unavailable, and a person's act and the system's are
 * written as before, with no word of a key. Once it has run, both columns of the pair are written on every
 * act, so a row whose actor is set again by another type of actor never keeps both.
 */
final class KeyColumns
{
    /** @var array<string, true> The columns found, as `table.column`. */
    private array $found = [];

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether a column is there, asked until it is found.
     *
     * @param  string  $column  The column, as `table.column`.
     *
     * @throws \LogicException When the connection is not one of Laravel's, or the column is not named with its table.
     */
    public function isThere(string $column): bool
    {
        if (! isset($this->found[$column])) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('A column is asked about through one of Laravel\'s connections.');
            }
            $parts = explode('.', $column);
            if (count($parts) !== 2) {
                throw new \LogicException('A column is named with its table.');
            }
            if ($this->connections->connection()->getSchemaBuilder()->hasColumn($parts[0], $parts[1])) {
                $this->found[$column] = true;
            }
        }

        return isset($this->found[$column]);
    }

    /**
     * The pair of columns that keeps who did an act, by their names, with the values to write: the person's
     * always, and once the key's column is there the key's too, null for a person's act and the system's. Every
     * write of an actor goes through this, an update as well as an insert.
     *
     * @param  ActedBy  $by  Who acts.
     * @param  string  $table  The table written.
     * @param  string  $verb  The act, as the columns name it: `canceled` for `canceled_by_person_id`.
     * @return array<string, ?int>
     *
     * @throws \LogicException When a key acts before its column is there: the act's guard was not asked.
     */
    public function columns(ActedBy $by, string $table, string $verb): array
    {
        $keyColumn = "{$verb}_by_integration_key_id";
        if (! $this->isThere("{$table}.{$keyColumn}")) {
            if ($by->key !== null) {
                throw new \LogicException("A key's act is refused until {$table}.{$keyColumn} is there.");
            }

            return ["{$verb}_by_person_id" => $by->person?->id];
        }

        return ["{$verb}_by_person_id" => $by->person?->id, $keyColumn => $by->key?->id];
    }

    /**
     * The refusal of a key's act while a column it would write is not there yet; null for a person's act,
     * the system's, and a key's once every column is there.
     *
     * @param  ActedBy  $by  Who acts.
     * @param  string  $doing  What the act is, as the words to the caller finish "You can't": `cancel registrations`.
     * @param  list<string>  $columns  The key's columns the act writes, each as `table.column`.
     */
    public function refusal(ActedBy $by, string $doing, array $columns): ?Refusal
    {
        if (! $by->isKey()) {
            return null;
        }
        foreach ($columns as $column) {
            if (! $this->isThere($column)) {
                return new Refusal(RefusalCode::Unavailable, "You can't {$doing} with an integration key until the update finishes.", "The migration that adds {$column} has not run.");
            }
        }

        return null;
    }
}
