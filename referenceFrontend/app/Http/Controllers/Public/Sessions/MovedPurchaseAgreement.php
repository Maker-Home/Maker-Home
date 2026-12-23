<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\Enums\PageReason;
use App\Http\Controllers\Public\Join\MovedJoiningAgreement;
use App\Support\Addresses\Addresses;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\RedirectResponse;

/**
 * An address of a class sign-up's signing step, or of its Sign, that names an agreement by its old key, which a
 * page left open may still hold: a permanent redirect (301) to the session's page, whose panel offers what is still
 * to sign, by the document's id (CNT-7).
 *
 * It calls nothing. An old key is shaped as {@see MovedJoiningAgreement::OLD_KEY}.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class MovedPurchaseAgreement
{
    /**
     * @param  Addresses  $addresses  The session's page.
     */
    public function __construct(private Addresses $addresses) {}

    /**
     * The redirect.
     */
    public function __invoke(string $sessionId): RedirectResponse
    {
        return new RedirectResponse($this->addresses->sessionById($sessionId, false), 301);
    }
}
