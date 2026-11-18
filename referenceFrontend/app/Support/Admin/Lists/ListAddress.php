<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * The address of an admin list as a record's page was given it, checked (docs/design.md ADM-1): the list
 * it names, its query as the list's reader kept it, and the address itself, which is the way back.
 */
final readonly class ListAddress
{
    /** The field of a record's page that carries the address of the list it was opened from. */
    public const string FIELD = 'from';

    /** The longest address that is read as a list's. */
    public const int LENGTH = 1000;

    /**
     * @param  ListDeclaration  $list  The list the address names.
     * @param  ListQuery  $query  Its query, as the list's reader kept it.
     * @param  string  $address  The address as given: a path of this site, with its query.
     */
    public function __construct(
        public ListDeclaration $list,
        public ListQuery $query,
        public string $address,
    ) {}
}
