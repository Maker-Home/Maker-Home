<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * An object in an operation's input that the contract writes once, as a named schema, for every
 * operation that takes the same object (docs/design.md API-1): `#[NamedInput('price', 'moneyInput')]` on
 * the form request, for the field `price`, or for the items of a list (`wording.*`). A client then has
 * one type for that object wherever it is sent, in place of one for each operation.
 *
 * The schema is still the form request's rules translated: two operations that name the same schema
 * must declare the same object, and the generator stops where they do not. A named input is never the
 * schema of an answer, so its name is its own (`moneyInput`, beside the answer's `money`).
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class NamedInput
{
    /**
     * @param  string  $field  The field as the rules write its key, such as `price` or `wording.*`.
     * @param  string  $schema  The schema's name, lowerCamelCase.
     */
    public function __construct(
        public string $field,
        public string $schema,
    ) {}
}
