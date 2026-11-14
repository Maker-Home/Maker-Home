<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

/**
 * A challenge to show before a checkout starts (docs/design.md SEC-15).
 */
final readonly class CheckoutChallenge
{
    /**
     * @param  string  $challengeId  The challenge's id. A checkout is started with the answer
     *                               `<challengeId>.<response>`: this id, a full stop, and the response
     *                               the challenge gave on the page. The id holds no full stop.
     * @param  array<string, string>  $parameters  What the page needs to show the challenge, by the
     *                                             names of the service behind it.
     */
    public function __construct(
        public string $challengeId,
        public array $parameters,
    ) {}
}
