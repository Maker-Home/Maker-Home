<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A challenge issued for one showing of a form (docs/design.md SEC-15).
 */
final readonly class Challenge
{
    /**
     * @param  string  $challengeId  The provider's id for it, sent back with the answer.
     * @param  array<string, string>  $parameters  What the page needs to show it, by the provider's own names.
     *
     * @throws ProviderNonsense When the id is empty.
     */
    public function __construct(
        public string $challengeId,
        public array $parameters,
    ) {
        if (trim($challengeId) === '') {
            throw new ProviderNonsense('A challenge has an id.');
        }
    }
}
