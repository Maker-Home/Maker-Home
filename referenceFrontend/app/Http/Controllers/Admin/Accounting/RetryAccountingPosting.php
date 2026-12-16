<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Accounting;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/accounting-postings/{postingId}/retry` and `/repost`: Retry, on a posting that failed or
 * waits for a person once they mended what it waited for (docs/design.md PAY-15, QBO-5, W-150), by
 * `retryAccountingPosting`; and Post again, on a posting whose object was deleted in the books, by
 * `repostAccountingPosting`, which the server refuses with `alreadyExists` while the books still hold it. Each
 * is pressed on the page Accounting postings or on the posting's line of a record's page, acts in place at
 * the first press, since it may be pressed again, and goes back to the page it was pressed on, where the
 * posting is drawn as it now stands; a refusal stands beside the button, in the server's words. Neither
 * takes an idempotency key: a retry is safe to repeat, the plugin finding an earlier try's object first.
 */
final readonly class RetryAccountingPosting
{
    /** The acts, by the route's word, each with its operation. */
    public const array ACTS = ['retry' => 'retryAccountingPosting', 'repost' => 'repostAccountingPosting'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The list, where the press came from no page of the admin screens.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of a posting's form, as its refusal names it.
     *
     * @param  string  $postingId  The posting.
     */
    public static function form(string $postingId): string
    {
        return 'retryPosting-'.$postingId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with the parts it redraws.
     * @param  string  $postingId  The posting, from the path.
     * @param  string  $act  `retry` or `repost`, as the route names it.
     */
    public function __invoke(Request $request, string $postingId, string $act): RedirectResponse
    {
        $operation = self::ACTS[$act] ?? self::ACTS['retry'];
        $path = RefererPage::path($request);
        $backTo = ($path !== null && str_starts_with($path, '/admin/') ? RefererPage::at($request, $this->urls->to($path)) : null)
            ?? $this->urls->route(AccountingPostingList::ROUTE);
        $result = $operation === self::ACTS['repost'] ? $this->api->repostAccountingPosting($postingId) : $this->api->retryAccountingPosting($postingId);
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, $operation, self::form($postingId), $backTo);
        }

        // The part the press redraws is the one its form names: the list here, a record's posting line elsewhere.
        return $this->outcome->shown($request, $backTo, 'postingsList');
    }
}
