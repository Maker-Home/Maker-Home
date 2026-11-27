<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RenewRecurringItemRequest;
use App\Enums\PageReason;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/store/recurring/{recurringItemId}/renewals`: Keep it, a recurring item of the member's that
 * was included with their plan and is no longer (docs/design.md SVC-8, SVC-11, `renewRecurringItem`). What
 * is charged goes to the saved card and is carried out by a worker, so the browser goes on to the Store's
 * page that waits for the charge, as a purchase's does ({@see ShowStoreCharge}), which goes back to the page
 * the card was drawn on once it is paid; one that charges nothing
 * goes back to the page the card Recurring was drawn on ({@see RecurringPage}), whose card the modal then
 * redraws in place, with a line that says until when it is kept. It sends the total the modal drew as
 * `expectedTotal` ({@see AmountShown}), so nothing is charged that the member was not shown: where the server
 * refuses it as `priceChanged`, the modal is drawn again from a fresh read with the server's words. The form's key is sent once, so a second
 * press keeps it once, and the same key is sent again after an answer whose outcome is not known. A refusal
 * goes back to the form, in the API's words. A recurring item of someone else's is answered by the API as
 * one that does not exist.
 */
#[AnswersWith(PageReason::Payment)]
final readonly class KeepRecurringItem
{
    /** The name of the form, for a refusal shown on it. */
    public const string FORM = 'keepRecurring';

    /** What is said once it is kept, where the answer names no day it is kept until. */
    public const string KEPT = 'It is yours.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Keep it.
     *
     * @param  Request  $request  The form, with its idempotency key the page the card was drawn on, and the tag it was drawn with.
     * @param  string  $recurringItemId  The recurring item's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): RedirectResponse
    {
        $from = RecurringPage::tryFrom(FormInput::text($request, RecurringPage::FIELD)) ?? RecurringPage::Store;
        $backTo = $this->urls->route('portal.store.keep', ['recurringItemId' => $recurringItemId, RecurringPage::FIELD => $from->value], false);
        // The total the modal drew from the renewal, sent as it is: the server charges it or refuses it as
        // priceChanged, and the modal is then drawn again from a fresh read. A form that carries none is
        // drawn again, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, ShowKeepRecurringItem::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'renewRecurringItem', self::FORM, $backTo);
        }
        $kept = $this->api->renewRecurringItem($recurringItemId, new RenewRecurringItemRequest($shown), PaymentForms::keyOf($request, $this->keys), $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'renewRecurringItem', self::FORM, $backTo, ['recurringItemId' => $recurringItemId]);
        }
        if ($kept->charge !== null) {
            return new RedirectResponse($this->urls->route('portal.store.charge', ['chargeId' => $kept->charge->id] + $from->query(), false), 303);
        }
        $recurring = $kept->recurringItem;

        return $this->outcome->done($request, $this->urls->route($from->route(), [], false), $recurring === null || $recurring->paidThrough === null
            ? self::KEPT
            : $recurring->item->name.' is yours until '.MembershipWords::day($recurring->paidThrough).'.');
    }
}
