<?php

declare(strict_types=1);

namespace Tests\Support\Includes;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;

/**
 * An include made to order, for the tests of the registry, the reader and the walk: it declares what it
 * is given, and gives what its closure answers, counting each time it is asked.
 */
final class SampleRecordInclude implements RecordInclude
{
    /** How many times it was asked to give. */
    public int $given = 0;

    /**
     * @param  RecordIncludeName  $name  Its name.
     * @param  Permission  $permission  Its permission.
     * @param  \Closure(object, Caller): object  $give  What it gives.
     * @param  Reauthentication  $reauthentication  The reauthentication it asks.
     * @param  non-empty-list<TokenScope>  $scopes  Its scopes.
     * @param  ?string  $continuedBy  The list that goes on from it; null for an object.
     * @param  ?int  $size  Its size; null for an object.
     * @param  ?class-string  $resource  Its resource class; null for a list.
     * @param  ?VisibilityClass  $namesClass  The private class of the person it names; null for none.
     */
    public function __construct(
        private readonly RecordIncludeName $name,
        private readonly Permission $permission,
        private readonly \Closure $give,
        private readonly Reauthentication $reauthentication = Reauthentication::None,
        private readonly array $scopes = [TokenScope::Everything],
        private readonly ?string $continuedBy = 'listPersonMessages',
        private readonly ?int $size = 10,
        private readonly ?string $resource = null,
        private readonly ?VisibilityClass $namesClass = null,
    ) {}

    /**
     * Its name.
     */
    #[\Override]
    public function name(): RecordIncludeName
    {
        return $this->name;
    }

    /**
     * The permission it was made with, alone.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [$this->permission];
    }

    /**
     * The reauthentication it asks.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return $this->reauthentication;
    }

    /**
     * Its scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return $this->scopes;
    }

    /**
     * The private class of the person it was made with; null for none.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return $this->namesClass;
    }

    /**
     * One statement.
     */
    #[\Override]
    public function statements(): int
    {
        return 1;
    }

    /**
     * The list that goes on from it.
     */
    #[\Override]
    public function getListOperationId(): ?string
    {
        return $this->continuedBy;
    }

    /**
     * Its size.
     */
    #[\Override]
    public function size(): ?int
    {
        return $this->size;
    }

    /**
     * Its resource class.
     *
     * @return ?class-string
     */
    #[\Override]
    public function resource(): ?string
    {
        return $this->resource;
    }

    /**
     * What its closure answers.
     *
     * @param  object  $record  The record.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): object
    {
        $this->given++;

        return ($this->give)($record, $caller);
    }
}
