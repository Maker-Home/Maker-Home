<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\ReadByOperationInPath;
use App\Support\PublicId;

/**
 * The id of a record a search found, as a path names it (docs/design.md ADM-1, ADM-14): only the id, which
 * the operation reads through the group's source, for its caller, so the record is given only where the
 * group's final check would give it.
 */
final readonly class SearchResultId implements ReadByOperationInPath
{
    /**
     * @param  PublicId  $id  The record's public id.
     */
    public function __construct(public PublicId $id) {}
}
