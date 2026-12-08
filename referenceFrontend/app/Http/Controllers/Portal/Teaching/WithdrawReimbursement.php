<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/teaching/{eventId}/reimbursements/{reimbursementRequestId}`: Withdraw, beside a reimbursement
 * request that waits on the class's card (`withdrawReimbursementRequest`, docs/design.md INS-9), behind the kit's
 * "are you sure". The person's requests are drawn again, the one withdrawn reading Withdrawn; a refusal is shown
 * in that part, in the server's words. It goes with the request's version tag as the card drew it
 * ({@see RecordTags}).
 */
final readonly class WithdrawReimbursement
{
    /** The start of the form's name on the card; the request's id follows. */
    public const string FORM = 'withdrawReimbursement-';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The class's card.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The form's name for one request.
     *
     * @param  string  $reimbursementRequestId  The request.
     */
    public static function form(string $reimbursementRequestId): string
    {
        return self::FORM.$reimbursementRequestId;
    }

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $reimbursementRequestId  The request.
     */
    public function __invoke(Request $request, string $eventId, string $reimbursementRequestId): RedirectResponse
    {
        $card = $this->urls->route('portal.teaching.class', ['eventId' => $eventId]);
        $form = self::form($reimbursementRequestId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawReimbursementRequest', $form, $card);
        }
        $withdrawn = $this->api->withdrawReimbursementRequest($reimbursementRequestId, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawReimbursementRequest', $form, $card);
        }

        return $this->outcome->shown($request, $card, ShowTeachingCard::REIMBURSEMENTS);
    }
}
