<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Reimbursements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/payments/reimbursements/{reimbursementRequestId}`, on Billing, and
 * `DELETE /portal/teaching/{sessionId}/reimbursements/{reimbursementRequestId}`, on a class's card: Withdraw,
 * beside a reimbursement request that waits (`withdrawReimbursementRequest`, docs/design.md PAY-74), behind the
 * kit's "are you sure". The person's requests are drawn again where they were pressed, the one withdrawn reading
 * Withdrawn; a refusal is shown in that part, in the server's words. It goes with the request's version tag as
 * the page drew it ({@see RecordTags}).
 */
final readonly class WithdrawReimbursement
{
    /** The start of the form's name on the page; the request's id follows. */
    public const string FORM = 'withdrawReimbursement-';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  Billing or the class's card.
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
     * @param  Request  $request  The form, whose route names the request and, on a class's card, the class.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        // Read by name: the card's path names the class before the request, and Billing's names no class.
        $reimbursementRequestId = (string) $request->route('reimbursementRequestId');
        $sessionId = $request->route('sessionId');
        $sessionId = is_string($sessionId) ? $sessionId : null;
        $page = $sessionId === null ? $this->urls->route('portal.payments') : $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
        $form = self::form($reimbursementRequestId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawReimbursementRequest', $form, $page);
        }
        $withdrawn = $this->api->withdrawReimbursementRequest($reimbursementRequestId, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawReimbursementRequest', $form, $page);
        }

        return $this->outcome->shown($request, $page, $sessionId === null ? ShowPayments::REIMBURSEMENTS : ShowTeachingCard::REIMBURSEMENTS);
    }
}
