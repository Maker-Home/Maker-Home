<?php

declare(strict_types=1);

namespace Tests\Support\Includes;

use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;

/**
 * A sample include that is not for every caller its permission reaches: it declares itself as the sample include it
 * wraps, and answers whether a caller is given it as the test says.
 */
final class SampleGrantedToSomeInclude implements GrantedToSome, RecordInclude
{
    /** How many times it was asked whether a caller is given it. */
    public int $asked = 0;

    /**
     * @param  SampleRecordInclude  $sample  The include it declares itself as.
     * @param  bool  $given  Whether every caller is given it.
     */
    public function __construct(
        public readonly SampleRecordInclude $sample,
        private readonly bool $given,
    ) {}

    /**
     * Whether the caller is given it, as the test said.
     *
     * @param  object  $record  The record.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        $this->asked++;

        return $this->given;
    }

    /**
     * The sample's name.
     */
    #[\Override]
    public function name(): RecordIncludeName
    {
        return $this->sample->name();
    }

    /**
     * The sample's permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->sample->permissions();
    }

    /**
     * The sample's reauthentication.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return $this->sample->reauthentication();
    }

    /**
     * The sample's scopes.
     *
     * @return list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return $this->sample->scopes();
    }

    /**
     * The sample's class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return $this->sample->getVisibilityClass();
    }

    /**
     * The sample's statements.
     *
     * @return positive-int
     */
    #[\Override]
    public function statements(): int
    {
        return $this->sample->statements();
    }

    /**
     * The sample's list.
     */
    #[\Override]
    public function getListOperationId(): ?string
    {
        return $this->sample->getListOperationId();
    }

    /**
     * The sample's size.
     */
    #[\Override]
    public function size(): ?int
    {
        return $this->sample->size();
    }

    /**
     * The sample's resource.
     *
     * @return ?class-string
     */
    #[\Override]
    public function resource(): ?string
    {
        return $this->sample->resource();
    }

    /**
     * What the sample gives.
     *
     * @param  object  $record  The record.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): object
    {
        return $this->sample->resolve($record, $caller);
    }
}
