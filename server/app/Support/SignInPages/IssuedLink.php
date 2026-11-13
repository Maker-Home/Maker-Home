<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Models\SignInPages\SignInLink;

/**
 * A link just made (docs/design.md SEC-20, SEC-32): its record, which keeps the fingerprint, and its
 * full address, which carries the secret and is handed once to the message or the terminal it goes to,
 * and kept nowhere.
 */
final readonly class IssuedLink
{
    /**
     * @param  SignInLink  $link  The record.
     * @param  string  $address  The link's full address, with its secret.
     */
    public function __construct(
        public SignInLink $link,
        #[\SensitiveParameter] public string $address,
    ) {}
}
