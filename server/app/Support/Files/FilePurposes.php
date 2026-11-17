<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Every purpose files are kept for (docs/design.md SEC-17), as each part declares its own in its
 * service provider. One per process, bound as a singleton. The first purpose declared for a type of record is
 * handed on, so the files part can guard that type's deletion while a record of it holds a file
 * (decision 51 of the plan).
 */
final class FilePurposes
{
    /** @var array<string, FilePurpose> The purposes, by name. */
    private array $purposes = [];

    /**
     * @param  ?\Closure(class-string): void  $firstOfOwner  Told each type of record the first time a
     *                                                       purpose names it; nothing is told when null.
     */
    public function __construct(private readonly ?\Closure $firstOfOwner = null) {}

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
        $first = $this->ownedBy($purpose->owner) === [];
        $this->purposes[$purpose->key] = $purpose;
        if ($first && $this->firstOfOwner !== null) {
            ($this->firstOfOwner)($purpose->owner);
        }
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
     * A purpose by its name, or null where no part declares it.
     *
     * @param  string  $key  Its name.
     */
    public function find(string $key): ?FilePurpose
    {
        return $this->purposes[$key] ?? null;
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
