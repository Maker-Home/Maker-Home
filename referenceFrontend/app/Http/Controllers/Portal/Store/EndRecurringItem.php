<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/store/recurring/{recurringItemId}/ending`: End one of the member's recurring items, or
 * Stop a donation (docs/design.md POR-20, SVC-8, PAY-18, `endRecurringItem`). An item is charged no more
 * and runs to the end of what is paid, with nothing given back, and its unit stays theirs until an admin
 * finds it empty; a donation stops at once. One asked to end already is answered as it is, so the same
 * press made twice is one. Back to the page the card Recurring was drawn on ({@see RecurringPage}), with
 * what came of it at the top, or the API's refusal in the item's row on the card. Another person's recurring item is answered by the
 * API as one that does not exist.
 */
final readonly class EndRecurringItem
{
    /** The name of the card's forms, for a refusal the card shows in the refused item's row. */
    public const string FORM = 'recurring';

    /** The field of each form that names its item, kept for the page a refusal comes back to. */
    public const string ITEM = 'recurringItemId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries its token, the page it was sent from and the tag it was drawn with.
     * @param  string  $recurringItemId  The recurring item's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): RedirectResponse
    {
        $from = RecurringPage::tryFrom(FormInput::text($request, RecurringPage::FIELD)) ?? RecurringPage::Store;
        $page = $this->urls->route($from->route(), [], false);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endRecurringItem', self::FORM, $page);
        }
        $ended = $this->api->endRecurringItem($recurringItemId, $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endRecurringItem', self::FORM, $page, ['recurringItemId' => $recurringItemId]);
        }

        return $this->outcome->done($request, $page, StoreWords::ended($ended));
    }
}
