<?php

declare(strict_types=1);

namespace App\Support\Stage;

/**
 * What a fixture made, as plain values ({@see FixtureCaller}): each record as its type and its public id.
 */
final readonly class FixtureResult
{
    /**
     * @param  null|bool|int|float|string|array<array-key, mixed>  $made  What it made.
     */
    public function __construct(public null|bool|int|float|string|array $made) {}
}
