<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Support\Contract\Example;

/** An outside script a checkout page loads for a payment plugin's fields (SEC-18). */
#[Example(['url' => 'https://js.pay.example.org/v3/checkout.js', 'integrity' => 'sha384-oqVuAfXRKap7fdgcCY5uykM6+R9GqQ8K/uxy9rx7HNQlGYl1kPzQho1wx4JwY8wC'])]
final readonly class CheckoutsExternalScript
{
    /**
     * @param  string  $url  Its HTTPS URL, on one of the script hosts.
     * @param  ?string  $integrity  The integrity value its company publishes for it, which the page writes with it; null where it gives none.
     */
    public function __construct(
        public string $url,
        public ?string $integrity,
    ) {}
}
