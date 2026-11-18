<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * Which field of a list's record a filter of the list reads (docs/design.md API-5, SEC-10), said on the
 * form request where its rules are: `#[Filter('standing')]` for a filter named for the field it filters,
 * `#[Filter('planId', reads: 'plan')]` where the record's field has another name, and
 * `#[Filter('raisedFrom', reads: 'raisedAt')]` for each bound of a range. The field is a property of the
 * resource class of one row of the list, and the permission that shows it is that field's own: its
 * {@see ShownWith}, or on a person's record the permission its visibility class is seen with for every
 * person. A filter on what a row does not carry says the permission that shows it with a
 * {@see ShownWith} of its own, `#[Filter('savedMethod', shownWith: new ShownWith(...))]`.
 *
 * The contract writes that permission on the query field as `x-shownWith`, a list of them where any of
 * several shows it, and writes none where every caller who may call the list holds it. An order is not
 * declared here: each value of `sort` names the field it orders by, a leading minus aside, and the
 * contract writes `sort`'s `x-shownWith` as a map of each value that asks a permission to that
 * permission. The generator stops at a filter that names a field the rules do not declare, one named
 * twice, one that both reads a field and says its own permission, a field a row does not carry, and a
 * request that declares filters and answers no list. A neighbors read declares the filters of its list,
 * and its fields are those of its list's row.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Filter
{
    /**
     * @param  string  $field  The query field of the filter, by its key as the rules write it.
     * @param  ?string  $reads  The field of the row it reads, where it is not named the same.
     * @param  ?ShownWith  $shownWith  The permission that shows what it reads, where a row carries no field of it.
     */
    public function __construct(
        public string $field,
        public ?string $reads = null,
        public ?ShownWith $shownWith = null,
    ) {}
}
