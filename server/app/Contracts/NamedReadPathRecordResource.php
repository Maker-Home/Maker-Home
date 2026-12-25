<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Contract\TagReads;

/**
 * The answer of a record that says which operation gives the tag a write takes of it (API-26): a record built
 * by what one read calls, by a class that more than one read answers, or as a part of another record's answer.
 * The contract writes that operation as `x-ifMatch.readOperationId` ({@see TagReads}). Any other record's read is
 * found from the class its answer makes.
 */
interface NamedReadPathRecordResource extends PathRecordResource
{
    /**
     * The controller of the read whose answer, or a row of whose answer, gives the record's tag.
     *
     * @return class-string
     */
    public function read(): string;
}
