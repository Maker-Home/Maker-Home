<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\NamedReadPathRecordResource;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The answer of a record that is one row, as its read gives it to the caller, built again under the row's lock
 * for the check of a write's `If-Match` (API-26): the row the path parameter names, locked
 * `FOR UPDATE` as the writes of such a record lock it, then built by what the read itself calls, and nothing
 * to a caller without the permission the read declares on its route for that record ({@see ReadPermission}),
 * who so drew no version. A part registers one for each such parameter beside its resolver
 * ({@see PathRecords::registerResource()}).
 *
 * @template TModel of Model
 */
final readonly class LockedRowResource implements NamedReadPathRecordResource
{
    /**
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     * @param  string  $parameter  The path parameter that names the record.
     * @param  class-string<TModel>  $model  The record's model.
     * @param  class-string  $read  The read's controller, whose declared permission is asked.
     * @param  Closure(TModel, Caller): ?object  $toResource  What the read builds for a caller from the row; null where
     *                                                        the read would give the caller no answer.
     * @param  ?class-string  $tagRead  The read whose answer gives the record's tag, where it is not `$read`: the
     *                                  read of the record the row is a part of, for a read that answers a file.
     */
    public function __construct(
        private ReadPermission $reads,
        private string $parameter,
        private string $model,
        private string $read,
        private Closure $toResource,
        private ?string $tagRead = null,
    ) {}

    /**
     * The read whose answer gives the record's tag: the one whose permission is asked, unless another is named.
     *
     * @return class-string
     */
    #[\Override]
    public function read(): string
    {
        return $this->tagRead ?? $this->read;
    }

    /**
     * Lock the row the path names, and answer it as its read would; nothing where the read would refuse the
     * caller.
     *
     * @param  ResolvedPath  $path  The path's records, the row among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?object
    {
        $named = $path->records[$this->parameter] ?? null;
        if (! $named instanceof $this->model || ! $this->reads->isGrantedFor($caller, $this->read, $named)) {
            return null;
        }
        $locked = $this->model::query()->whereKey($named->getKey())->lockForUpdate()->first();

        return $locked instanceof $this->model ? ($this->toResource)($locked, $caller) : null;
    }
}
