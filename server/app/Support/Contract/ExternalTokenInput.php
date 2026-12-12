<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * An input field of an operation that carries a token an outside system gave, which is a credential at
 * that system (docs/design.md LOG-3, R269): a payment company's token for a saved method.
 * `#[ExternalTokenInput('pairs.*.oldToken')]` on the form request, once for each such field. The contract
 * marks the field as a secret, as it marks a {@see SecretInput}, and the generated client marks the body
 * that carries it sensitive; it is never logged, kept, put in an address or repeated back. It is apart
 * from {@see SecretInput} because a person's own secret is typed into a first-party frontend alone, while
 * such a token is sent by an admin from any client, so an operation of any type may take one.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class ExternalTokenInput
{
    /**
     * @param  string  $field  The field as the rules write its key, such as `pairs.*.oldToken`.
     */
    public function __construct(
        public string $field,
    ) {}
}
