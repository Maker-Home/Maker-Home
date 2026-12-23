<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Ids;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/store/waitlist-entries/{itemWaitlistEntryId}`: Leave the waitlist, or No thanks on a unit
 * offered from it, which passes the unit on at once (SVC-10).
 *
 * Each is behind an "are you sure", since neither can be undone. The form names the page the press was made
 * on ({@see self::FROM}), the item's page or the Store, and the press redraws that page's part
 * ({@see ShowStoreItem::WAITLIST}, {@see ShowStore::OFFERS}) with the server's words. The form carries an
 * idempotency key of its own, which the operation, a DELETE, does not take. The press is the member's own
 * act, never drawn disabled for want of a permission: the server refuses whoever may not leave.
 */
final readonly class LeaveItemWaitlist
{
    /** The name of the leaving forms, for a refusal drawn beside the press. */
    public const string FORM = 'itemWaitlistLeave';

    /** The form's field that names the page it was sent from: an item's id, or {@see self::STORE}. */
    public const string FROM = 'from';

    /** The value of {@see self::FROM} that names the Store. */
    public const string STORE = 'store';

    /** The field of each form that names its entry, kept for the page a refusal comes back to. */
    public const string ENTRY = 'itemWaitlistEntryId';

    /** The field that says the press was No thanks on a unit offered, and not Leave the waitlist. */
    public const string TURNED_DOWN = 'turnedDown';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page the press was made on.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Leave.
     *
     * @param  Request  $request  The form: the page it was sent from, its entry which press it was, and the tag it was drawn with.
     */
    public function __invoke(Request $request, string $itemWaitlistEntryId): RedirectResponse
    {
        $from = FormInput::text($request, self::FROM);
        $backTo = preg_match(Ids::REGEX, $from) === 1
            ? $this->urls->route('portal.store.item', ['itemId' => $from], false)
            : $this->urls->route('portal.store', [], false);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'leaveItemWaitlist', self::FORM, $backTo);
        }
        $left = $this->api->leaveItemWaitlist($itemWaitlistEntryId, $etag);
        if ($left instanceof Refusal) {
            return $this->outcome->refused($request, $left, 'leaveItemWaitlist', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, FormInput::text($request, self::TURNED_DOWN) === '1' ? StoreWords::TURNED_DOWN : StoreWords::LEFT_WAITLIST);
    }
}
