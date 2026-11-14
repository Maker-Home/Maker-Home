<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * An input field of an operation that is a secret (docs/design.md API-1, LOG-3): a password, a code, a
 * recovery code, a passkey's answer or a link's secret. `#[SecretInput('password')]` on the form request,
 * once for each such field. The contract marks the field as a secret and the generated client marks its
 * parameter sensitive; it is never logged, kept, put in an address or repeated back, and only an operation
 * a first-party frontend alone may call takes one.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class SecretInput
{
    /**
     * @param  string  $field  The field as the rules write its key, such as `password`.
     */
    public function __construct(
        public string $field,
    ) {}
}
