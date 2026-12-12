<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\Caller;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\RecordShapes;
use App\Support\Api\ResolvedPath;

/**
 * The answer of a record given to clients in more than one shape (docs/design.md API-26): its read, and the
 * rows of the lists that give it in classes of their own. A write takes the `etag` of any shape the caller is
 * given. {@see IfMatchCheck} builds, under the one lock, the caller's shapes whose mark matches the tag sent,
 * in their fixed order, and stops at the first that is equal. A fingerprint carries its class's field names,
 * so two shapes never share a tag, and a summary is no shape. The contract lists the shapes under the write's
 * `x-ifMatch`.
 */
interface ShapedPathRecordResource extends PathRecordResource
{
    /**
     * The classes the record's shapes are built as, in the order they are tried, each once.
     *
     * @return non-empty-list<class-string>
     */
    public function shapes(): array;

    /**
     * Lock the record's rows until the transaction ends, in the order its writers lock them, and give its
     * shapes for the caller, each built only when it is reached.
     *
     * @param  ResolvedPath  $path  The records the write's path named, the one the name stands for among them.
     * @param  Caller  $caller  Who is calling.
     * @return ?RecordShapes Null where the record is gone, and so given in no shape.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RecordShapes;
}
