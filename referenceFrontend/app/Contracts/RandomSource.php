<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Where the frontend's random values come from: a sign-in's secret and its state, and each request's
 * id. A test gives a fixed source.
 */
interface RandomSource
{
    /**
     * Random bytes, from a source fit for secrets.
     *
     * @param  int  $length  How many bytes, at least one.
     */
    public function bytes(int $length): string;
}
