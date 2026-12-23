<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * Every address under /admin/agreements: a permanent redirect (301) to the Documents screen with its filter
 * Signing set to the documents that must be signed, since an agreement is a document that must be signed
 * (CNT-7).
 *
 * It calls nothing: the page it leads to asks for sign-in and checks what it is given, as it does for any
 * address.
 */
final readonly class AgreementsMoved
{
    /**
     * @param  UrlGenerator  $urls  The Documents screen.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The redirect.
     */
    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse($this->urls->route(DocumentsList::ROUTE, [DocumentsList::SIGNING => DocumentsList::SIGNED]), 301);
    }
}
