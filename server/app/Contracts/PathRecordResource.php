<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\Caller;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\PathRecords;
use App\Support\Api\ResolvedPath;

/**
 * Builds again, under the write's own lock, the record a write's `If-Match` names, as one caller is given it
 * (docs/design.md API-26): what {@see IfMatchCheck} compares the tag with.
 *
 * The part that owns the record registers one beside its path's resolver ({@see PathRecords::registerResource()}),
 * under the path parameter that names it, or, for a record named by nothing of its own, under the record's
 * type in lowerCamelCase. It calls what the record's read already calls, or its list's row where the record has
 * no read of one, never a copy of it, and asks whether the caller may read it as the read asks it, the read's
 * own permission included. A record given to clients in several shapes registers a
 * {@see ShapedPathRecordResource} instead, whose answer is the ordered, lazy list of its shapes.
 */
interface PathRecordResource
{
    /**
     * Lock the record's row until the transaction ends, through the part's own lock where it has one, and build
     * its answer for the caller.
     *
     * @param  ResolvedPath  $path  The records the write's path named, the one the name stands for among them.
     * @param  Caller  $caller  Who is calling.
     * @return ?object The resource the record's read builds for the caller, or its list's row where it has no
     *                 read of one; null where the record's read would give the caller no answer, who then drew
     *                 no version and is asked no tag.
     */
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?object;
}
