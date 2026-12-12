<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\HasDeferredSteps;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;

/**
 * The migrations this process knows: their files, which have applied, and their deferred steps.
 *
 * The files are those of `database/migrations/` and of every folder registered with Laravel's migrator,
 * the same set `migrate` runs. A migration is named by its file name without `.php`, as Laravel's
 * migration record names it. A migration's object is made from its file each time it is asked for, so
 * its deferred steps are read as the file has them now.
 */
final readonly class MigrationCatalogue
{
    /**
     * @param  Migrator  $migrator  Laravel's migrator, which holds the registered folders and the record.
     * @param  Filesystem  $files  Reads a migration file.
     * @param  string  $defaultFolder  The application's own migrations folder.
     */
    public function __construct(
        private Migrator $migrator,
        private Filesystem $files,
        private string $defaultFolder,
    ) {}

    /**
     * Register more folders of migrations for this process, as `migrate --path` reads them.
     *
     * @param  list<string>  $folders  Absolute paths of folders.
     * @return true|Refusal A refusal (`invalidArgument`) when one is not an absolute path to a folder; then none
     *                      is registered.
     */
    public function addFolders(array $folders): true|Refusal
    {
        foreach ($folders as $folder) {
            if (! str_starts_with($folder, '/') || ! is_dir($folder)) {
                return new Refusal(
                    RefusalCode::InvalidArgument,
                    "A folder of migrations is given as an absolute path to a folder; '{$folder}' is not one.",
                    'Each --path is an absolute path to an existing folder.',
                );
            }
        }
        foreach ($folders as $folder) {
            $this->migrator->path($folder);
        }

        return true;
    }

    /**
     * Every migration file, by name, in name order.
     *
     * @return array<string, string> Name to path.
     */
    public function files(): array
    {
        /** @var array<string, string> $files */
        $files = $this->migrator->getMigrationFiles([...$this->migrator->paths(), $this->defaultFolder]);

        return $files;
    }

    /**
     * The migrations that have applied, in the order they did.
     *
     * @return list<string>
     */
    public function applied(): array
    {
        if (! $this->migrator->repositoryExists()) {
            return [];
        }
        /** @var list<string> $ran */
        $ran = array_values($this->migrator->getRepository()->getRan());

        return $ran;
    }

    /**
     * The migrations whose files exist and that have not applied, in the order they would.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        return array_values(array_diff(array_keys($this->files()), $this->applied()));
    }

    /**
     * A migration with deferred steps, made from its file.
     *
     * @param  string  $migration  The migration's name.
     * @return ?HasDeferredSteps Null when no file of that name exists, or its migration has no steps.
     */
    public function deferred(string $migration): ?HasDeferredSteps
    {
        $path = $this->files()[$migration] ?? null;
        if ($path === null) {
            return null;
        }
        $made = $this->files->getRequire($path);

        return $made instanceof HasDeferredSteps ? $made : null;
    }

    /**
     * The names among a list that a person's words pick out: the one named exactly, or else every one
     * that contains the words.
     *
     * @param  string  $words  What the person typed.
     * @param  list<string>  $among  The names to choose from.
     * @return list<string>
     */
    public function matching(string $words, array $among): array
    {
        if (in_array($words, $among, true)) {
            return [$words];
        }

        return array_values(array_filter($among, static fn (string $name): bool => $words !== '' && str_contains($name, $words)));
    }
}
