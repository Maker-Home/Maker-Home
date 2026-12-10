<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What an outside system sent back to the address a person was returned to after granting access
 * (docs/design.md INT-17): the code of one use, and its other fields as it sent them, such as the
 * company's id. The state was checked by the core before the plugin is handed this.
 */
final readonly class OAuthReturn
{
    /**
     * @param  string  $code  The code to exchange for tokens.
     * @param  string  $returnAddress  The address the person was returned to, which the exchange names again.
     * @param  array<string, string>  $fields  Its other fields, by name, as sent.
     */
    public function __construct(
        #[\SensitiveParameter] public string $code,
        public string $returnAddress,
        public array $fields = [],
    ) {}

    /**
     * One of its other fields; null when it was not sent.
     *
     * @param  string  $name  The field's name.
     */
    public function field(string $name): ?string
    {
        return $this->fields[$name] ?? null;
    }
}
