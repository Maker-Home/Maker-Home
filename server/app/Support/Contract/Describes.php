<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * What a field of an operation's input means to a client, said on the form request where its rules are
 * (docs/design.md API-1): `#[Describes('Only memberships on this plan.', field: 'planId')]` for one
 * field of the query or the body, and `#[Describes('Only the fields sent are changed.')]`, with no
 * field, for a JSON body as a whole. The contract writes it as the field's `description`, and the
 * generator stops at one that names a field the rules do not declare.
 *
 * Only what the rules cannot say is said here: what a field is for, what it is measured against and
 * what leaving it out means. Its type and its bounds are the rules'.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Describes
{
    /**
     * @param  string  $text  The words, one or more whole sentences.
     * @param  ?string  $field  A field at the top of the query or the body, by its name; null for the body as a whole.
     */
    public function __construct(
        public string $text,
        public ?string $field = null,
    ) {}
}
