<?php

declare(strict_types=1);

namespace Tests\Support\SignIn\LinkOperations;

use App\Support\PublicId;

/**
 * The answer of the stand-in operation of a link's scope: the record reached, by its id.
 */
final readonly class LinkSubjectAnswer
{
    /**
     * @param  PublicId  $id  The record's id.
     */
    public function __construct(public PublicId $id) {}
}
