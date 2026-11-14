<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * An input field of an operation that carries a credential a person showed and a reader scanned
 * (docs/design.md LOG-3, ACC-8, R269): a printed code, and later a badge's code or a card's number.
 * `#[PresentedCredentialInput('credential')]` on the form request, once for each such field. The contract
 * marks the field as a secret, as it marks a {@see SecretInput}, and the generated client marks the body
 * that carries it sensitive; it is never logged, kept, put in an address or repeated back. It is apart
 * from {@see SecretInput}, which a first-party frontend alone sends, and from {@see OutsideTokenInput},
 * which an outside system gave, because a reader or any other integration sends a scanned credential
 * with a key of its own.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class PresentedCredentialInput
{
    /**
     * @param  string  $field  The field as the rules write its key, such as `credential`.
     */
    public function __construct(
        public string $field,
    ) {}
}
