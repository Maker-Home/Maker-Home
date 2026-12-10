<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

/**
 * The check of the origin a frontend states for itself on a call through its key (docs/design.md API-13):
 * what the API layer asks before it keeps that origin, so a link the call causes lands where the browser
 * is. The sign-in pages bind it, since they know which frontends are first-party.
 */
interface FrontendOrigins
{
    /**
     * The origin a call through a frontend's key stated, while it is exactly the origin of one of the
     * return addresses of the registered client that live marked key names; null otherwise, so an origin
     * that fails is dropped and never trusted.
     *
     * @param  string  $keyId  The key's public id.
     * @param  string  $stated  What the call stated in `MH-Frontend-Origin`.
     * @return ?string As `https://host[:port]`, in canonical form.
     */
    public function statedOriginThrough(string $keyId, string $stated): ?string;
}
