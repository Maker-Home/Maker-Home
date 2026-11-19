<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\ActedBy;
use App\Support\Api\Caller;

/**
 * Who makes a decision on a block from registering or a no-show (docs/design.md EVT-21, API-22): the
 * person signed in, or an integration key that calls alone, so every decision names who made it.
 */
final readonly class DecidingAdmin
{
    /**
     * @param  ActedByCaller  $actors  Who the caller acts as.
     */
    public function __construct(private ActedByCaller $actors) {}

    /**
     * Who the caller decides as.
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?ActedBy The person signed in, or the key alone; null for any other caller, which each
     *                  decision refuses `noCredential`.
     */
    public function of(Caller $caller): ?ActedBy
    {
        return $this->actors->signedIn($caller);
    }
}
