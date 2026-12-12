<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * An address of a joining's signing step, or of its Sign, that names an agreement by its old key, as a
 * page left open from before agreements were documents still holds it (docs/design.md CNT-7): a permanent
 * redirect (301) to the purchase's own page, which sends the person on to what is still to sign, by the
 * document's id. It calls nothing: the page it leads to reads the purchase as it does for any address.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class MovedJoiningAgreement
{
    /** What an old key looks like at most, short enough never to be read as a document's id. */
    public const string OLD_KEY = '[a-z][A-Za-z0-9]{0,20}';

    /**
     * @param  UrlGenerator  $urls  The purchase's page.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The redirect.
     *
     * @param  string  $purchaseId  The purchase, from the path.
     */
    public function __invoke(string $purchaseId): RedirectResponse
    {
        return new RedirectResponse(JoinSteps::purchasePage($this->urls, $purchaseId), 301);
    }
}
