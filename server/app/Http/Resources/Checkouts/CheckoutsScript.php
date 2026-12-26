<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Support\Contract\Example;

/**
 * A payment plugin's own checkout script (SEC-18): the small
 * script that mounts its fields and hands back what the payer's entry gave, which a frontend serves from
 * its own origin, with its integrity value and the hosts a page that runs it must allow. It sets
 * `window.mhCheckoutPlugin` with `mount(element, settings)` and `submit()`.
 */
#[Example(['text' => 'export function mount(element, settings) { /* draws the payment fields */ }', 'integrity' => 'sha384-oqVuAfXRKap7fdgcCY5uykM6+R9GqQ8K/uxy9rx7HNQlGYl1kPzQho1wx4JwY8wC'])]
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
