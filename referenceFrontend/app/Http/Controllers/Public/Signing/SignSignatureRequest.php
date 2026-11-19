<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignSignatureRequestAgreementRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\AgreementTick;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sign/{signatureRequestId}/signature`: the press of Sign on the page a code or a link to sign the
 * waiver opens (docs/design.md AGR-2, AGR-6, AGR-8, `signSignatureRequestAgreement`). With what this
 * browser keeps for that request alone ({@see SigningCredentials}), the version the page drew, the name
 * typed and the form's idempotency key, so a second press signs once. The box that says the person agrees
 * must be ticked and the name typed: without either nothing is sent, and the page says so at that field,
 * with what was typed kept. Signed, the code or the link is forgotten and the page says it is signed.
 * Refused, it goes back to the page in the server's words; a refusal that says the request no longer
 * works for this browser forgets the code or the link, so the page draws no form. Where the browser keeps
 * nothing for the request, the page that says it no longer works.
 */
final readonly class SignSignatureRequest
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signSignatureRequest';

    /** The field of the name typed, as the operation names it. */
    public const string NAME_FIELD = 'nameAsSigned';

    /** The field of the agreement's key the page drew. */
    public const string KEY_FIELD = 'agreementKey';

    /** The field of the version the page drew. */
    public const string VERSION_FIELD = 'versionNumber';

    /** What the page says at the box where it was not ticked. */
    public const string NOT_TICKED = 'Tick the box to agree.';

    /** What the page says at the name where none was typed. */
    public const string NO_NAME = 'Type your full legal name.';

    /** What the page says once it is signed. */
    public const string DONE = '✓ Signed. Your instructor will see you checked in. You can close this page.';

    /** The line after signing a request made for a person at onboarding, which checks nobody in. */
    public const string DONE_FOR_PERSON = 'Signed. You can close this page.';

    /** The name under which the request's words are kept for the page that says it is signed. */
    public const string SIGNED = 'signing.signed';

    /** The refusals after which this browser's code or link no longer works for the request. */
    private const array FORGOTTEN_ON = [RefusalCode::SignatureRequestRefused, RefusalCode::NotFound, RefusalCode::OverLimit];

    /**
     * @param  SigningCredentials  $credentials  What this browser keeps for the request.
     * @param  FormOutcome  $outcome  Back to the page, with the server's words.
     * @param  AdminFeedback  $feedback  The words for the page after the press.
     * @param  OrganizationTime  $time  The class's day, in the organization's time zone.
     * @param  UrlGenerator  $urls  The page, and the page that says it no longer works.
     */
    public function __construct(
        private SigningCredentials $credentials,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private OrganizationTime $time,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box, the name typed, and the agreement's key and version the page drew.
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $signatureRequestId): RedirectResponse
    {
        $page = $this->urls->route('signing.show', ['signatureRequestId' => $signatureRequestId], false);
        $credential = $this->credentials->for($signatureRequestId);
        if ($credential === null) {
            return new RedirectResponse($this->urls->route('signing.notWorking', [], false), 303);
        }
        $name = trim(FormInput::text($request, self::NAME_FIELD));
        $faults = array_filter([
            AgreementTick::FIELD => AgreementTick::isTicked($request) ? null : self::NOT_TICKED,
            self::NAME_FIELD => $name === '' ? self::NO_NAME : null,
        ]);
        if ($faults !== []) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, (string) reset($faults), $faults, null), self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $version = FormInput::text($request, self::VERSION_FIELD);
        $signed = $credential->api->signSignatureRequestAgreement(
            $signatureRequestId,
            new SignSignatureRequestAgreementRequest(FormInput::text($request, self::KEY_FIELD), ctype_digit($version) ? (int) $version : 0, $name, $credential->secret ?? Omitted::Field),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($signed instanceof Refusal) {
            if (in_array(RefusalCode::tryFrom($signed->error->code), self::FORGOTTEN_ON, true)) {
                $this->credentials->forget($signatureRequestId);
            }

            return $this->outcome->refused($request, $signed, 'signSignatureRequestAgreement', self::FORM, $page);
        }
        $this->credentials->forget($signatureRequestId);
        $this->feedback->keep(self::SIGNED, ShowSignatureRequest::heading($signed, $this->time->zone()));
        $this->feedback->done($signed->event === null ? self::DONE_FOR_PERSON : self::DONE);

        return new RedirectResponse($page, 303);
    }
}
