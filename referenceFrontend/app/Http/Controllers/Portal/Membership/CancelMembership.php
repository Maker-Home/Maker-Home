<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Membership;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/memberships/{membershipId}/cancellation`: cancel the membership (docs/design.md MEM-9,
 * `cancelMembership`). The payer is asked no reauthentication. Back to Billing, whose membership card says the
 * day it ends, as the API answers it, or which shows the API's refusal at the top. A membership canceled already is
 * answered as it stands, so the same press made twice is one.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class CancelMembership
{
    /** The name the cancel keeps what it gave back under, for the membership's card. */
    public const string REFUNDED = 'membershipRefunded';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  Billing.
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
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $page = $this->urls->route('portal.payments');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelMembership', ShowPayments::MEMBERSHIP_FORM, $page);
        }
        $canceled = $this->api->cancelMembership($membershipId, $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelMembership', ShowPayments::MEMBERSHIP_FORM, $page, ['membershipId' => $membershipId]);
        }

        $refunded = self::refundLine($canceled);
        if ($refunded !== null) {
            $this->outcome->keep(self::REFUNDED, ['words' => $refunded]);
        }

        return $this->outcome->done($request, $page, 'Membership canceled');
    }

    /**
     * What the membership's card says beside the cancel of one whose first term waited (<x-kept-line>): what went
     * back to the payment method and what was added to the credit, each as the server answered it (MEM-24). Null
     * for any other cancel.
     *
     * @param  Membership  $canceled  The server's answer.
     */
    public static function refundLine(Membership $canceled): ?string
    {
        $words = [];
        $back = $canceled->givenBack;
        if ($back !== null && $back->amount > 0) {
            $words[] = MoneyAmount::shown($back->amount, $back->currency).' is being refunded to the payment method you used.';
        }
        $credit = $canceled->heldAsCredit;
        if ($credit !== null && $credit->amount > 0) {
            $words[] = MoneyAmount::shown($credit->amount, $credit->currency).' was added to your credit. It shows on your Billing page.';
        }

        return $words === [] ? null : implode(' ', $words);
    }
}
