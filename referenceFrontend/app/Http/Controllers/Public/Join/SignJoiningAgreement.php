<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SignAgreementRequest;
use App\ApiClient\SignPurchaseAgreementRequest;
use App\Http\Controllers\Portal\Agreements\NoLongerAsked;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\AgreementTick;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /join/purchases/{purchaseId}/agreements/{documentId}/versions/{versionNumber}/signature`: the
 * person signs one agreement of a joining with the full name they typed (docs/design.md D243, D282, AGR-2),
 * sent once under the form's idempotency key. The box that says they agree must be ticked: without it
 * nothing is sent, and the page says so ({@see AgreementTick}). A visitor signs on the purchase (`signPurchaseAgreement`), and the
 * signature becomes theirs when the payment makes them. A person who was signed in when they started
 * signs on their own record (`signAgreement`), which the purchase then reads. Signed, the browser goes on
 * to the next agreement, or to the purchase's own page to pay; refused, back to the agreement's page in
 * the server's words, with the name typed put back. Signed on the person's record and refused because the
 * document no longer asks to be signed ({@see NoLongerAsked}), the browser goes on to the purchase's own
 * page, with the server's words drawn there as its refusal. A purchase this session did not start is the
 * page that says so.
 */
final readonly class SignJoiningAgreement
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signJoiningAgreement';

    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase, read with its secret.
     * @param  PortalPerson  $person  Who signs, for a person signed in.
     * @param  FormOutcome  $outcome  On to the next step, or back to the page with a refusal.
     * @param  NoLongerAsked  $gone  Whether a refusal says the document no longer asks to be signed.
     * @param  AdminFeedback  $feedback  That refusal, for the purchase's page.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private NoLongerAsked $gone,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box and the name as signed.
     * @param  string  $purchaseId  The purchase's id.
     * @param  string  $documentId  The agreement's document id.
     * @param  string  $versionNumber  The version's number.
     */
    public function __invoke(Request $request, string $purchaseId, string $documentId, string $versionNumber): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null) {
            return $this->joining->notHere();
        }
        $page = $this->urls->route('join.agreement', ['purchaseId' => $purchaseId, 'documentId' => $documentId, 'versionNumber' => $versionNumber], false);
        if (! AgreementTick::isTicked($request)) {
            return $this->outcome->refused($request, AgreementTick::refusal(), $kept->onRecord ? 'signAgreement' : 'signPurchaseAgreement', self::FORM, $page);
        }
        $signed = $kept->onRecord ? $this->signOnRecord($request, $documentId, (int) $versionNumber) : $this->api->signPurchaseAgreement(
            $purchaseId,
            new SignPurchaseAgreementRequest($kept->secret, $documentId, (int) $versionNumber, FormInput::text($request, 'nameAsSigned')),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        $gone = $signed instanceof Refusal && $kept->onRecord ? $this->gone->refusal($signed, 'signAgreement') : null;
        if ($gone !== null) {
            $this->feedback->refused($gone, ShowJoining::FORM);

            return new RedirectResponse(JoinSteps::purchasePage($this->urls, $purchaseId), 303);
        }
        if ($signed instanceof Refusal) {
            return $this->outcome->refused($request, $signed, $kept->onRecord ? 'signAgreement' : 'signPurchaseAgreement', self::FORM, $page);
        }
        $purchase = $signed instanceof Purchase ? $signed : $this->joining->read($kept);

        return $this->outcome->done($request, $purchase instanceof Purchase ? JoinSteps::next($this->urls, $purchase) : JoinSteps::purchasePage($this->urls, $purchaseId), JoinSteps::SIGNED);
    }

    /**
     * Sign on the record of the person signed in.
     *
     * @param  Request  $request  The form.
     * @param  string  $documentId  The agreement's document id.
     * @param  int  $versionNumber  The version's number.
     * @return true|Refusal True once signed; the refusal of the read of who is signed in, or of the signature.
     */
    private function signOnRecord(Request $request, string $documentId, int $versionNumber): true|Refusal
    {
        $token = $this->person->token();
        if ($token === null) {
            return new Refusal(new RefusalError(
                RefusalCode::SignInNeeded->value,
                'You were signed out. Sign in again, then come back to sign this.',
                'The joining was started signed in, and nobody is signed in now.',
                [],
                null,
                null,
                null, null, null, null,
                null,
                null,
                null,
                null,
                null,
                null,
            ));
        }
        if (! $token instanceof CurrentToken) {
            return $token;
        }
        $signed = $this->api->signAgreement($token->personId, new SignAgreementRequest($documentId, $versionNumber, FormInput::text($request, 'nameAsSigned')), FormInput::text($request, IdempotencyKeys::FIELD));

        return $signed instanceof Refusal ? $signed : true;
    }
}
