<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/certifications/{certificationId}`: delete a certification (docs/design.md CERT-1,
 * deleteCertification), from the "are you sure" on its page. It is kept on record with its holdings, takes
 * no change and is granted to nobody. One still required by a tool or an area is refused in the API's
 * words, shown on its page beside Delete. Back to the list.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class DeleteCertification
{
    /** The form's name on its page. */
    public const string FORM = 'deleteCertification';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list, and the certification's page.
     * @param  AdminResponses  $responses  On to the list once it is done.
     * @param  FormOutcome  $outcome  Back to its page with the refusal beside Delete, or on to the dialog.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.certifications.show', ['certificationId' => $certificationId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'deleteCertification', self::FORM, $backTo);
        }
        $deleted = $this->api->deleteCertification($certificationId, $etag);
        if ($deleted instanceof Refusal) {
            return $this->outcome->refused($request, $deleted, 'deleteCertification', self::FORM, $backTo, ['certificationId' => $certificationId]);
        }

        return $this->responses->to($this->urls->route('admin.certifications.index'));
    }
}
