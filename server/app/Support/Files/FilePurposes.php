<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Every purpose files are kept for (docs/design.md SEC-17), as each part declares its own in its service
 * provider. One per process, bound as a singleton.
 */
final class FilePurposes
{
    /** @var array<string, FilePurpose> The purposes, by name. */
    private array $purposes = [];

    /**
     * Declare one purpose.
     *
     * @param  FilePurpose  $purpose  The purpose.
     *
     * @throws \LogicException When its name is declared already.
     */
    public function declare(FilePurpose $purpose): void
    {
        if (isset($this->purposes[$purpose->key])) {
            throw new \LogicException("The file purpose {$purpose->key} is declared twice.");
        }
        $this->purposes[$purpose->key] = $purpose;
    }

    /**
     * A declared purpose, by name.
     *
     * @param  string  $key  Its name.
     *
     * @throws \LogicException When no part declares it.
     */
    public function get(string $key): FilePurpose
    {
        return $this->purposes[$key] ?? throw new \LogicException("No part declares the file purpose {$key}.");
    }

    /**
     * The declared purposes whose files belong to records of a class.
     *
     * @param  class-string  $owner  The record's class.
     * @return list<FilePurpose>
     */
    public function ownedBy(string $owner): array
    {
        return array_values(array_filter($this->purposes, static fn (FilePurpose $purpose): bool => $purpose->owner === $owner));
    }
}
