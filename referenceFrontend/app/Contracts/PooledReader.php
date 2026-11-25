<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A reader that a card or a banner draws from, which can ask for what it draws before the page draws it
 * (docs/codingStandards.md, Pages: a page that needs several answers asks for them at once). It is bound
 * for the request, so the instance a view takes is the one that asked, and its getters ask first, so a
 * reader used alone works as it would without the page's asking.
 */
interface PooledReader
{
    /**
     * Add to the request's pool, once, the reads of what the page draws from this reader, and nothing
     * more. It sends nothing; the page sends the round.
     */
    public function ask(): void;
}
