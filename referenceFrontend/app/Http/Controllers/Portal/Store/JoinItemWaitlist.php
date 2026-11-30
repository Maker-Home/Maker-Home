<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\JoinItemWaitlistRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/store/{itemId}/waitlistEntries`: Join the waitlist, on the page of an item whose every
 * unit is taken (docs/design.md SVC-10, POR-20, `joinItemWaitlist`), for the signed-in person alone, as
 * the Store's buying is. Nothing is paid to join. The form's key is sent, and the same key again after
 * an answer whose outcome is unknown, so a second press joins once; an entry that stands is answered as
 * it is. Back to the item's page, which acts in place (public/assets/parts.js) and redraws the part
 * {@see ShowStoreItem::WAITLIST}, with what was done as a notice, or the refusal drawn in that part in
 * the server's words: a unit that freed meanwhile, the person not in good standing, an item that is not
 * numbered. It is the member's own act, as buying is, so it is never drawn disabled for want of a
 * permission: the server refuses whoever may not join, and its words are drawn in place.
 */
final readonly class JoinItemWaitlist
{
    /** The name of the form, for a refusal drawn beside it. */
    public const string FORM = 'itemWaitlistJoin';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who joins.
     * @param  FormOutcome  $outcome  Back to the item's page.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The item's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Join.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.store.item', ['itemId' => $itemId], false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $joined = $this->api->joinItemWaitlist($token->person->id, new JoinItemWaitlistRequest($itemId), PaymentForms::keyOf($request, $this->keys));

        return $joined instanceof Refusal
            ? $this->outcome->refused($request, $joined, 'joinItemWaitlist', self::FORM, $backTo)
            : $this->outcome->done($request, $backTo, StoreWords::JOINED_WAITLIST);
    }
}
