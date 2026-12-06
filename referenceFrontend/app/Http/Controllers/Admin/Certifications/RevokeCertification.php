<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RevokeCertificationHoldingRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PersonSections;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/certificationHoldings/{certificationHoldingId}/revocation`: revoke a person's certification
 * with the reason typed (docs/design.md CERT-9, revokeCertificationHolding). Access to what it gates stops
 * at once, and a later grant starts a new holding. Where the API asks for a reauthentication, the dialog
 * that confirms it is you is drawn over the form's page and its one answer sends the form again. Back to
 * the Access section of the holder's page, or to the certification's where the form was opened from there.
 */
final readonly class RevokeCertification
{
    /** The form's name on its page. */
    public const string FORM = 'revokeCertification';

    /** The hidden field that says the form was opened from the certification's page. */
    public const string FROM_CERTIFICATION = 'fromCertification';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages to go back to and the form's.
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
     * @param  Request  $request  The form, with `reason` and whether it came from the certification's page, and the tag it was drawn with.
     * @param  string  $certificationHoldingId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $certificationHoldingId): RedirectResponse
    {
        $fromCertification = FormInput::ticked($request, self::FROM_CERTIFICATION);
        $backTo = $this->urls->route('admin.certificationHoldings.revoke', ['certificationHoldingId' => $certificationHoldingId] + ($fromCertification ? ShowRevokeCertification::FROM : OpenedFrom::keptOrSent($request)));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'revokeCertificationHolding', self::FORM, $backTo);
        }
        $revoked = $this->api->revokeCertificationHolding($certificationHoldingId, new RevokeCertificationHoldingRequest(FormInput::text($request, 'reason')), $etag);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokeCertificationHolding', self::FORM, $backTo, ['certificationHoldingId' => $certificationHoldingId]);
        }
        $to = $fromCertification
            ? $this->urls->route('admin.certifications.show', ['certificationId' => $revoked->certification->id])
            : $this->urls->route('admin.people.show', ['personId' => $revoked->person->id, ...OpenedFrom::keptOrSent($request)]).'#'.PersonSections::ACCESS;

        return $this->outcome->shown($request, $to, $fromCertification ? ShowCertification::HOLDERS : 'personCertifications personSummary personGettingStarted');
    }
}
