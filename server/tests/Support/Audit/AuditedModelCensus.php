<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\WorkingTable;
use App\Services\Audit\AuditRecordNames;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Compares each record model's declared audit classes with its table's columns in the run's database
 * (docs/design.md AUD-9, SEC-10): every column but the row key is declared, nothing declared is
 * missing, and every column that refers to another row declares what it refers to.
 *
 * And it reads every record table for what would change a record with no entry, or leave an entry short
 * (AUD-1): a column the database fills by itself (a default or a generated column; the row key and
 * `public_id` excepted), whose value the model never holds, so a created entry would miss it and a later
 * change would record it as having had none, and a foreign key whose action on delete or on update is
 * anything but no action or restrict, which would remove or change rows of a record table by itself. A
 * default a record needs is set on its model; a migration that adds a NOT NULL column to a table with
 * rows gives the default and drops it again in the same migration. A record table is every table the
 * write guard treats as one: every table of the `public` schema but the working tables, the trail's own
 * two included.
 */
final class AuditedModelCensus
{
    /** The only actions a record table's foreign key may take. */
    private const array QUIET_ACTIONS = ['no action', 'restrict'];

    /**
     * Each record model the audit trail cannot name (docs/design.md AUD-7): one registered with the name reader
     * in none of its three ways, and one named through its parent whose parent column is not one of its
     * references to a record or not an ordinary field, or whose parent's type has no name of its own.
     *
     * @param  list<class-string<Model&AuditedRecord>>  $models  The models.
     * @param  AuditRecordNames  $names  The name reader, with every part's registrations.
     * @return list<string>
     */
    public static function nameFindings(array $models, AuditRecordNames $names): array
    {
        $findings = [];
        foreach ($models as $class) {
            $type = (new $class)->getAuditRecordType();
            if (! $names->has($type)) {
                $findings[] = $class::auditParent() === null
                    ? "{$class}: is not named in the audit trail; register it with AuditRecordNames or declare auditParent()"
                    : "{$class}: declares a parent but is not registered to be named through it";

                continue;
            }
            if (! $names->namedThroughParent($type)) {
                continue;
            }
            $column = (string) $class::auditParent();
            $parent = $class::auditReferences()[$column]->record ?? null;
            if ($parent === null) {
                $findings[] = "{$class}: its parent column {$column} is not one of its references to a record";

                continue;
            }
            if (($class::auditColumnClasses()[$column] ?? null) !== AuditClass::Ordinary) {
                $findings[] = "{$class}: its parent column {$column} is not ordinary, so its parent would name what the trail keeps apart";

                continue;
            }
            $parentType = (new $parent)->getAuditRecordType();
            if (! $names->has($parentType) || $names->namedThroughParent($parentType)) {
                $findings[] = "{$class}: its parent {$parent} has no name of its own";
            }
        }

        return $findings;
    }

    /**
     * Every record model under `app/Models/`.
     *
     * @return list<class-string<Model&AuditedRecord>>
     */
    public static function applicationModels(): array
    {
        $root = dirname(__DIR__, 3).'/app/Models';
        $models = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\Models\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            if (class_exists($class) && is_subclass_of($class, Model::class) && is_subclass_of($class, AuditedRecord::class)) {
                $models[] = $class;
            }
        }
        sort($models);

        return $models;
    }

    /**
     * What is wrong with each model's declaration, as `Class: column` lines.
     *
     * @param  list<class-string<Model&AuditedRecord>>  $models  The models.
     * @return list<string>
     */
    public static function findings(array $models): array
    {
        $findings = [];
        foreach ($models as $class) {
            $model = new $class;
            $columns = array_diff(Schema::getColumnListing($model->getTable()), [$model->getKeyName()]);
            $declared = array_keys($class::auditColumnClasses());
            foreach (array_diff($columns, $declared) as $column) {
                $findings[] = "{$class}: {$column} has no audit class";
            }
            foreach (array_diff($declared, $columns) as $column) {
                $findings[] = "{$class}: {$column} is declared but not a column";
            }
            $references = array_keys($class::auditReferences());
            $referring = array_unique([...self::foreignKeyColumns($model->getTable()), ...array_filter($columns, static fn (string $column): bool => str_ends_with($column, '_id') && $column !== 'public_id')]);
            foreach (array_diff($referring, $references) as $column) {
                $findings[] = "{$class}: {$column} refers to another row and declares no reference";
            }
            foreach (array_diff($references, $columns) as $column) {
                $findings[] = "{$class}: {$column} is a declared reference but not a column";
            }
        }

        return $findings;
    }

    /**
     * Every record table in the run's database: every table of the `public` schema that is not a working
     * table.
     *
     * @return list<string>
     */
    public static function recordTables(): array
    {
        $tables = [];
        foreach (Schema::getTables() as $table) {
            /** @var array{name: string, schema: string} $table */
            if ($table['schema'] === 'public' && WorkingTable::tryFrom($table['name']) === null) {
                $tables[] = $table['name'];
            }
        }
        sort($tables);

        return $tables;
    }

    /**
     * What is wrong with some record tables themselves, as `table: column` lines: a column the database
     * fills, and a foreign key that acts by itself.
     *
     * @param  list<string>  $tables  The tables, each as `Schema` takes it, with its schema when not `public`.
     * @return list<string>
     */
    public static function tableFindings(array $tables): array
    {
        $findings = [];
        foreach ($tables as $table) {
            $primary = [];
            foreach (Schema::getIndexes($table) as $index) {
                /** @var array{columns: list<string>, primary: bool} $index */
                if ($index['primary']) {
                    $primary = $index['columns'];
                }
            }
            foreach (Schema::getColumns($table) as $column) {
                /** @var array{name: string, default: ?string, generation: ?array<string, mixed>} $column */
                if (in_array($column['name'], [...$primary, 'public_id'], true)) {
                    continue;
                }
                if ($column['default'] !== null) {
                    $findings[] = "{$table}: {$column['name']} has a database default; a record's default is set on its model";
                }
                if ($column['generation'] !== null) {
                    $findings[] = "{$table}: {$column['name']} is generated by the database; a record's every value is written by its model";
                }
            }
            /** @var list<array{name: string, on_update: ?string, on_delete: ?string}> $foreignKeys */
            $foreignKeys = Schema::getForeignKeys($table);
            foreach ($foreignKeys as $foreignKey) {
                foreach (['on_delete' => 'on delete', 'on_update' => 'on update'] as $key => $words) {
                    if (! in_array($foreignKey[$key], self::QUIET_ACTIONS, true)) {
                        $findings[] = "{$table}: {$foreignKey['name']} acts {$words} (".($foreignKey[$key] ?? 'unknown').'); a record changes only through its audit path';
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * The columns of a table that are part of a foreign key, as the database has them.
     *
     * @param  string  $table  The table.
     * @return list<string>
     */
    private static function foreignKeyColumns(string $table): array
    {
        $columns = [];
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            /** @var array{columns: list<string>} $foreignKey */
            array_push($columns, ...$foreignKey['columns']);
        }

        return $columns;
    }
}
