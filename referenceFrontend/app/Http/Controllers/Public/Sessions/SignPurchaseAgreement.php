<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SignPurchaseAgreementRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/purchases/{purchaseId}/agreements/{documentId}/versions/{versionNumber}/attendees/{attendee}/signature`:
 * a person who registers without signing in signs an agreement their held purchase asks, on its own page
 * (docs/design.md D243, AGR-2, AGR-8, `signPurchaseAgreement`), with the name they typed, the version the
 * page drew, for whom, and the form's idempotency key, so a second press signs once. The signature is
 * kept with the purchase and recorded on the person when they are put on record. Signed, it goes back to
 * the session's panel, which shows it signed; refused, back to the page, with the server's words and the
 * name typed put back. Where this browser holds no such purchase, it goes back to the session's page.
 */
final readonly class SignPurchaseAgreement
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signPurchaseAgreement';

    /** What the panel says once it is signed. */
    public const string DONE = 'Agreement signed';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  FormOutcome  $outcome  Back to the panel, or to the page.
     * @param  UrlGenerator  $urls  The page, and the session's page.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Addresses $addresses,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key and the name as signed.
     * @param  string  $sessionId  The session, from the path.
     * @param  string  $purchaseId  The purchase, from the path.
     * @param  string  $documentId  The agreement's document id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     * @param  string  $attendee  Who signs it, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId, string $documentId, string $versionNumber, string $attendee): RedirectResponse
    {
        $backTo = $this->addresses->sessionById($sessionId);
        $secret = $this->held->secretOf($sessionId, $purchaseId);
        if ($secret === null) {
            return $this->outcome->shown($request, $backTo, NonmemberSide::PART);
        }
        $page = $this->urls->route('sessions.purchaseAgreement', ['sessionId' => $sessionId, 'purchaseId' => $purchaseId, 'documentId' => $documentId, 'versionNumber' => $versionNumber, 'attendee' => $attendee]);
        $signed = $this->api->signPurchaseAgreement(
            $purchaseId,
            new SignPurchaseAgreementRequest($secret, $documentId, (int) $versionNumber, FormInput::text($request, 'nameAsSigned'), (int) $attendee),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($signed instanceof Refusal) {
            return $this->outcome->refused($request, $signed, 'signPurchaseAgreement', self::FORM, $page);
        }

        return $this->outcome->done($request, $backTo, self::DONE);
    }
}
