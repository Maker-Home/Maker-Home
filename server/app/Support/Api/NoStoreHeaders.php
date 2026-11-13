<?php

declare(strict_types=1);

namespace App\Support\Api;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * A response's headers with `Cache-Control` written exactly as set (docs/design.md SEC-62).
 *
 * Symfony's own header bag adds `private` to any `Cache-Control` that names neither `public` nor
 * `private`, so `no-store` would leave as `no-store, private`; the contract's header is exactly
 * `no-store`.
 */
final class NoStoreHeaders extends ResponseHeaderBag
{
    /**
     * Mark a response not to be stored anywhere along the way, with every other header kept.
     *
     * @param  Response  $response  The response.
     */
    public static function apply(Response $response): void
    {
        $headers = new self($response->headers->allPreserveCase());
        $headers->set('Cache-Control', 'no-store');
        $response->headers = $headers;
    }

    /**
     * The header as it was set, with nothing added.
     */
    #[\Override]
    protected function computeCacheControlValue(): string
    {
        return $this->getCacheControlHeader();
    }
}
