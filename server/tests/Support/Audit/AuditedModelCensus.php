<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Compares each record model's declared audit classes with its table's columns in the run's database
 * (docs/design.md AUD-9, SEC-10): every column but the row key is declared, nothing declared is
 * missing, and every column that refers to another row declares what it refers to.
 */
final class AuditedModelCensus
{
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
            $declared = array_keys($class::auditClasses());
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
