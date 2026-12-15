<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * What a rate limit class is counted by (docs/design.md SEC-7): the `countedBy` of each entry of
 * `x-catalogues.rateLimitClasses`.
 */
enum CountedBy: string
{
    /** The caller's address, an IPv6 one by its /64 prefix at least. */
    case Address = 'address';

    /** What the call is aimed at: an account, an address a message would go to, a session. */
    case Target = 'target';

    /** The signed-in person. */
    case Person = 'person';

    /** The token, so a personal token is a source of its own. */
    case Token = 'token';

    /** The integration key. */
    case Key = 'key';
}
