<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SignInPages\LinkType;

/**
 * A link a browser opened, now kept in its session by its public id (docs/design.md API-13, SEC-20,
 * SEC-32, R191): its type, which an operation answers and by which a first-party frontend draws its own
 * page of the link; the page of that type on the server's pages, whose address carries no secret, which
 * a page of the server sends the browser on to; and the id of this opening, which a first-party
 * frontend's press names.
 */
final readonly class LinkOpened
{
    /**
     * @param  LinkType  $type  The link's type.
     * @param  string  $next  The path of the page that says what a press of it would do.
     * @param  string  $openingId  The id of this opening, a public id: a later opening in the same browser
     *                             replaces it.
     */
    public function __construct(
        public LinkType $type,
        public string $next,
        public string $openingId,
    ) {}
}
