<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SignInPages\LinkKind;

/**
 * A link a browser opened, now kept in its session by its public id (docs/design.md SEC-20, SEC-32,
 * R191): its kind, which an operation answers, and the page of that kind on the server's pages, whose
 * address carries no secret, which a page sends the browser on to; and the id of this opening, which a
 * first-party frontend's press names.
 */
final readonly class LinkOpened
{
    /**
     * @param  LinkKind  $kind  The link's kind.
     * @param  string  $next  The path of the page that says what a press of it would do.
     * @param  string  $openingId  The id of this opening, a public id: a later opening in the same browser
     *                             replaces it.
     */
    public function __construct(
        public LinkKind $kind,
        public string $next,
        public string $openingId,
    ) {}
}
