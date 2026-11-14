<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

/**
 * An answer the contract can carry and the client cannot: its schema, `omitted`, takes the name of a
 * class the client writes for itself.
 */
final readonly class Omitted
{
    /**
     * @param  string  $note  Some text.
     */
    public function __construct(public string $note) {}
}
