<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\SignAgreementRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\AgreementTick;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/agreements/{documentId}/versions/{versionNumber}/signature`: the person signed in signs
 * an agreement for themselves on its own page (docs/design.md AGR-2, AGR-5, D282, `signAgreement`), with
 * the full name they typed, the version the page drew and the form's idempotency key, so a second press
 * signs once. The box that says they agree must be ticked: without it nothing is sent, and the page says
 * so ({@see AgreementTick}).
 * The server records where it was signed. Signed, it goes back to where the page was opened from, the
 * event's panel or the profile, which then shows it signed; refused, back to the page, with the server's
 * words and the name typed put back. Refused because the document no longer asks to be signed
 * ({@see NoLongerAsked}), it goes on to where it would have come back to, with the server's words drawn as a refusal.
 */
final readonly class SignAgreement
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signAgreement';

    /** What the page it goes back to says once it is signed. */
    public const string DONE = 'Signed. It is kept on your profile.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who signs.
     * @param  FormOutcome  $outcome  Back to where it came from, or to the page.
     * @param  NoLongerAsked  $gone  Whether a refusal says the document no longer asks to be signed.
     * @param  AdminFeedback  $feedback  That refusal, for the page the person goes on to.
     * @param  UrlGenerator  $urls  The page, and the way back.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private NoLongerAsked $gone,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box, the name as signed, and the event to come back to.
     * @param  string  $documentId  The agreement's document id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     */
    public function __invoke(Request $request, string $documentId, string $versionNumber): RedirectResponse
    {
        $back = AgreementReturn::of($request);
        $page = $this->urls->route('portal.agreements.sign', ['documentId' => $documentId, 'versionNumber' => $versionNumber, ...$back->carried()]);
        if (! AgreementTick::isTicked($request)) {
            return $this->outcome->refused($request, AgreementTick::refusal(), 'signAgreement', self::FORM, $page);
        }
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $page);
        }
        $signed = $this->api->signAgreement(
            $token->personId,
            new SignAgreementRequest($documentId, (int) $versionNumber, FormInput::text($request, 'nameAsSigned')),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        $gone = $signed instanceof Refusal ? $this->gone->refusal($signed, 'signAgreement') : null;
        if ($gone !== null) {
            $this->feedback->refused($gone);

            return new RedirectResponse($back->address($this->urls), 303);
        }
        if ($signed instanceof Refusal) {
            return $this->outcome->refused($request, $signed, 'signAgreement', self::FORM, $page);
        }

        return $this->outcome->done($request, $back->address($this->urls), self::DONE);
    }
}
