<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Support\Refusal;

/**
 * The lookup of a person's picture at Gravatar by the hash of their address (docs/design.md MEM-13,
 * SEC-65): the hash is all that leaves, and only to that service. Part of the system, not a plugin. On a
 * development site it reaches nothing and answers that there is no picture.
 */
interface GravatarLookup
{
    /**
     * Ask the service for the picture of an address.
     *
     * @param  string  $addressHash  The SHA-256, in hex, of the trimmed, lower-cased address.
     * @return string|Refusal|null The picture's bytes as the service sent them, not yet checked; null where
     *                             the service has none; a refusal with code `unavailable` or
     *                             `addressRefused` for any other answer, or none.
     */
    public function picture(string $addressHash): string|Refusal|null;
}
