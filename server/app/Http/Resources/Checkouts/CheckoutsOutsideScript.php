<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

/**
 * An outside script a checkout page loads for a payment plugin's fields (docs/design.md SEC-18, R360).
 */
final readonly class CheckoutsOutsideScript
{
    /**
     * @param  string  $address  Its HTTPS address, on one of the script hosts.
     * @param  ?string  $integrity  The integrity value its company publishes for it, which the page writes with it; null where it gives none.
     */
    public function __construct(
        public string $address,
        public ?string $integrity,
    ) {}
}
