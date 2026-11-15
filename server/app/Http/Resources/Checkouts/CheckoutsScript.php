<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

/**
 * A payment plugin's own checkout script (docs/design.md SEC-18; decision 23 of the plan): the small
 * script that mounts its fields and hands back what the payer's entry gave, which a frontend serves from
 * its own origin, with its integrity value and the hosts a page that runs it must allow. It sets
 * `window.mhCheckoutPlugin` with `mount(element, settings)` and `submit()`.
 */
final readonly class CheckoutsScript
{
    /**
     * @param  string  $text  The script's text.
     * @param  string  $integrity  Its integrity value: `sha384-` and its digest in base 64.
     * @param  CheckoutsHosts  $hosts  The hosts a page that runs it must allow.
     */
    public function __construct(
        public string $text,
        public string $integrity,
        public CheckoutsHosts $hosts,
    ) {}
}
