<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCertificationRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/certifications/{certificationId}/documents`: Choose documents' save, the documents a
 * certification carries set whole, in the order of the positions sent (docs/design.md CNT-7, PRM-5,
 * changeCertification), with `documentIds` alone, and back to its page, whose card Documents is redrawn.
 * changeCertification takes no version tag yet. It asks a recent reauthentication, as every change of a
 * certification does, so its first answer may draw the dialog that confirms it is you. A steward of its
 * area names only what it carries already and what they write: the server refuses any other, and the
 * refusal goes back to the form in its words, with the ticks sent put back.
 */
final readonly class ChangeCertificationDocuments
{
    /** The part of the certification's page that holds its documents, which the save redraws. */
    public const string PART = 'certificationDocuments';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The certification's page and the form.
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
     * @param  Request  $request  The form, with the documents ticked and the tag it was drawn with.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.certifications.documents', ['certificationId' => $certificationId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCertification', CarriedDocuments::FORM, $backTo);
        }
        $changed = $this->api->changeCertification($certificationId, new ChangeCertificationRequest(documentIds: CarriedDocuments::sent($request)), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCertification', CarriedDocuments::FORM, $backTo, ['certificationId' => $certificationId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.certifications.show', ['certificationId' => $certificationId]), 'The documents were saved.');
    }
}
