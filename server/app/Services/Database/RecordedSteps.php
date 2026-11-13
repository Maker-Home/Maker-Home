<?php

declare(strict_types=1);

namespace App\Services\Database;

/**
 * The migrations whose deferred steps this process recorded while migrating, in the order they applied,
 * so the command that ran `migrate` can schedule exactly those. One per process.
 */
final class RecordedSteps
{
    /** @var list<string> */
    private array $migrations = [];

    /**
     * Note that a migration's steps were recorded.
     *
     * @param  string  $migration  The migration's name.
     */
    public function add(string $migration): void
    {
        if (! in_array($migration, $this->migrations, true)) {
            $this->migrations[] = $migration;
        }
    }

    /**
     * The migrations noted since the last take, and forget them.
     *
     * @return list<string>
     */
    public function take(): array
    {
        $taken = $this->migrations;
        $this->migrations = [];

        return $taken;
    }
}
