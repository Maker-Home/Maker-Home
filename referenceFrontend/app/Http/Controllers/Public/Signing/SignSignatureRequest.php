<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\AgreementSigner;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignatureRequestStatus;
use App\ApiClient\SignSignatureRequestAgreementRequest;
use App\Http\Controllers\Portal\Agreements\NoLongerAsked;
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
 * browser keeps for that request alone ({@see SigningCredentials}), the version the page drew, whose part
 * it signs (`signer`: the person's own, or for a person under 18 a parent or guardian's), the name typed
 * and the form's idempotency key, so a second press signs once. Each part is a form of its own on the
 * page, by its name ({@see self::FORM}, {@see self::GUARDIAN_FORM}), so a refusal is drawn beside it. The box that says the person agrees
 * must be ticked and the name typed: without either nothing is sent, and the page says so at that field,
 * with what was typed kept. Signed, and the request signed with it, the code or the link is forgotten and
 * the page says it is signed. Where the first of a minor's two parts was signed, the request stays open:
 * what is kept stays, and the page says who signed and who signs now.
 * Refused, it goes back to the page in the server's words; a refusal that says the request no longer
 * works for this browser forgets the code or the link, so the page draws no form, and so does a refusal
 * that says the document no longer asks to be signed ({@see NoLongerAsked}), whose words the page draws as
 * its refusal, with nothing to press again. Where the browser keeps
 * nothing for the request, the page that says it no longer works.
 */
final readonly class SignSignatureRequest
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signSignatureRequest';

    /** The form of a parent or guardian's part, on the page of a person under 18. */
    public const string GUARDIAN_FORM = 'signSignatureRequestGuardian';

    /** The field of whose part the form signs, as the operation names it. */
    public const string SIGNER_FIELD = 'signer';

    /** The field of the name typed, as the operation names it. */
    public const string NAME_FIELD = 'nameAsSigned';

    /** The field of the agreement's document id the page drew. */
    public const string KEY_FIELD = 'documentId';

    /** The field of the version the page drew. */
    public const string VERSION_FIELD = 'versionNumber';

    /** What the page says at the box where it was not ticked. */
    public const string NOT_TICKED = 'Tick the box to agree.';

    /** What the page says at the name where none was typed. */
    public const string NO_NAME = 'Type your full legal name.';

    /** What the page says once it is signed. */
    public const string DONE = '✓ Signed. Your instructor will see you checked in. You can close this page.';

    /** The line after signing a request made for a person at onboarding, which checks nobody in. */
    public const string DONE_FOR_PERSON = '✓ Signed. You can close this page.';

    /** The name under which the request's words are kept for the page that says it is signed. */
    public const string SIGNED = 'signing.signed';

    /** The refusals after which this browser's code or link no longer works for the request. */
    private const array FORGOTTEN_ON = [RefusalCode::SignatureRequestRefused, RefusalCode::NotFound, RefusalCode::OverLimit];

    /**
     * @param  SigningCredentials  $credentials  What this browser keeps for the request.
     * @param  FormOutcome  $outcome  Back to the page, with the server's words.
     * @param  NoLongerAsked  $gone  Whether a refusal says the document no longer asks to be signed.
     * @param  AdminFeedback  $feedback  The words for the page after the press.
     * @param  OrganizationTime  $time  The class's day on the person's own phone, in the organization's time zone.
     * @param  UrlGenerator  $urls  The page, and the page that says it no longer works.
     */
    public function __construct(
        private SigningCredentials $credentials,
        private FormOutcome $outcome,
        private NoLongerAsked $gone,
        private AdminFeedback $feedback,
        private OrganizationTime $time,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box, the name typed, and the agreement's document id and version the page drew.
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $signatureRequestId): RedirectResponse
    {
        return $this->sign($request, $signatureRequestId, SigningPlace::phone($this->credentials, $this->time, $this->urls, $signatureRequestId));
    }

    /**
     * Sign, at the place the request is signed: with what the browser keeps there, back to that place's
     * page, and once the last part is signed to where that place says.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box, the name typed, and the agreement's document id and version the page drew.
     * @param  string  $signatureRequestId  The request, from the path.
     * @param  SigningPlace  $place  Where it is signed.
     */
    public function sign(Request $request, string $signatureRequestId, SigningPlace $place): RedirectResponse
    {
        $page = $place->page;
        $credential = $place->keeper->for($signatureRequestId);
        if ($credential === null) {
            return new RedirectResponse($place->notWorking, 303);
        }
        $signer = FormInput::text($request, self::SIGNER_FIELD) === AgreementSigner::Guardian->value ? AgreementSigner::Guardian : AgreementSigner::Person;
        $form = $signer === AgreementSigner::Guardian ? self::GUARDIAN_FORM : self::FORM;
        $name = trim(FormInput::text($request, self::NAME_FIELD));
        $faults = array_filter([
            AgreementTick::FIELD => AgreementTick::isTicked($request) ? null : self::NOT_TICKED,
            self::NAME_FIELD => $name === '' ? self::NO_NAME : null,
        ]);
        if ($faults !== []) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, (string) reset($faults), $faults, null), $form);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $version = FormInput::text($request, self::VERSION_FIELD);
        $signed = $credential->api->signSignatureRequestAgreement(
            $signatureRequestId,
            new SignSignatureRequestAgreementRequest(FormInput::text($request, self::KEY_FIELD), ctype_digit($version) ? (int) $version : 0, $name, $credential->secret ?? Omitted::Field, $signer),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        $gone = $signed instanceof Refusal ? $this->gone->refusal($signed, 'signSignatureRequestAgreement') : null;
        if ($gone !== null) {
            $place->keeper->forget($signatureRequestId);
            $this->feedback->refused($gone, $form);

            return new RedirectResponse($page, 303);
        }
        if ($signed instanceof Refusal) {
            if (in_array(RefusalCode::tryFrom($signed->error->code), self::FORGOTTEN_ON, true)) {
                $place->keeper->forget($signatureRequestId);
            }

            return $this->outcome->refused($request, $signed, 'signSignatureRequestAgreement', $form, $page);
        }
        if ($signed->status === SignatureRequestStatus::Open && $signed->stillToSign !== []) {
            $this->feedback->done($signer === AgreementSigner::Guardian ? self::guardianSigned($signed->forName) : self::personSigned($signed->forName));

            return new RedirectResponse($page, 303);
        }
        $place->keeper->forget($signatureRequestId);
        if ($place->finished !== null) {
            return ($place->finished)($signed);
        }
        $this->feedback->keep(self::SIGNED, ShowSignatureRequest::heading($signed, $place->time->zone()));
        $this->feedback->done($signed->event === null ? self::DONE_FOR_PERSON : self::DONE);

        return new RedirectResponse($page, 303);
    }

    /**
     * The line after a minor's own part, with the parent or guardian's still to sign: "✓ Sample Child
     * signed. Now a parent or guardian signs."
     *
     * @param  string  $name  The person's display name.
     */
    public static function personSigned(string $name): string
    {
        return '✓ '.$name.' signed. Now a parent or guardian signs.';
    }

    /**
     * The line after a parent or guardian's part, with the minor's own still to sign: "✓ A parent or
     * guardian signed. Now Sample Child signs."
     *
     * @param  string  $name  The person's display name.
     */
    public static function guardianSigned(string $name): string
    {
        return '✓ A parent or guardian signed. Now '.$name.' signs.';
    }
}
