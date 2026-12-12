<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\Enums\PageReason;
use App\Http\Controllers\Public\Join\MovedJoiningAgreement;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * An address of a class sign-up's signing step, or of its Sign, that names an agreement by its old key, as a
 * page left open from before agreements were documents still holds it (docs/design.md CNT-7): a permanent
 * redirect (301) to the event's page, whose panel offers what is still to sign, by the document's id. It
 * calls nothing. An old key is shaped as {@see MovedJoiningAgreement::OLD_KEY}.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class MovedPurchaseAgreement
{
    /**
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The redirect.
     *
     * @param  string  $eventId  The event, from the path.
     */
    public function __invoke(string $eventId): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('events.event', ['eventId' => $eventId], false), 301);
    }
}
