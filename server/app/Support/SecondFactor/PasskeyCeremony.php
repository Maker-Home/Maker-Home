<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

/**
 * The start of a passkey ceremony, registering one or answering a challenge (docs/design.md SEC-2,
 * D170): the options as the server keeps them until the answer comes, and the same options as the
 * browser's WebAuthn call takes them. A page keeps the first in the person's own server-side session and
 * hands the second to its script.
 */
final readonly class PasskeyCeremony
{
    /**
     * @param  string  $kept  The options as JSON, given back with the answer.
     * @param  array<array-key, mixed>  $forBrowser  The options for the browser, without empty values.
     */
    public function __construct(
        public string $kept,
        public array $forBrowser,
    ) {}
}
