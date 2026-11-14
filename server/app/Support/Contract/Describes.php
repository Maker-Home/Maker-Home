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
 * what leaving it out means. Its type and its bounds are the rules'. A field can also name a key inside
 * the input, as the rules write it (`wording.*.subject`), and the words go on that field wherever the
 * object is written, a named input included.
 *
 * A form request that checks its input beyond its rules, in an `after()` hook (a moment later than now,
 * two fields against each other), says what it checks on each field it can fail, with
 * `checkedBeyondRules: true`: no schema can say such a check, so these words are the contract's whole
 * account of it, and the generator stops at an `after()` that names no field so.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Describes
{
    /**
     * @param  string  $text  The words, one or more whole sentences.
     * @param  ?string  $field  A field of the query or the body, by its key as the rules write it; null for the body as a whole.
     * @param  bool  $checkedBeyondRules  Whether the words say a check the request's `after()` makes of the field.
     */
    public function __construct(
        public string $text,
        public ?string $field = null,
        public bool $checkedBeyondRules = false,
    ) {}
}
