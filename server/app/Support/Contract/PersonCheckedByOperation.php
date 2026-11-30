<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Http\Middleware\AnswerUnknownInputIds;
use App\Http\Middleware\ResolveInputIds;

/**
 * A field of a request that names a person whom the operation checks by its own rule, in place of the one person
 * check (docs/design.md SEC-10, PRM-15): a person it does not act on, such as whom a discount code is for, which it
 * never checked, or one it checks by a rule of its own, such as an access check asking what its answer tells of the
 * person. The step that resolves the input's ids
 * ({@see ResolveInputIds}) finds the person and does not ask whether the caller may address them, as it asks of every
 * other person an input names; an id of none is held, and the operation refuses it where it takes the person, in the
 * words it refuses a person its rule refuses ({@see AnswerUnknownInputIds}), so the two are answered alike. Each
 * use says why in `$reason`.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class PersonCheckedByOperation
{
    /**
     * @param  string  $field  The field, by its full path with `*` for an item of a list: `shares.*.personId`.
     * @param  string  $reason  Why the operation's own rule decides about the person.
     */
    public function __construct(
        public string $field,
        public string $reason,
    ) {}
}
