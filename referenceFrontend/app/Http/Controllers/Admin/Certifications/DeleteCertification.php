<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/certifications/{certificationId}`: delete a certification (docs/design.md CERT-1,
 * deleteCertification), from the "are you sure" on its page. It is kept on record with its holdings, takes
 * no change and is granted to nobody. One still required by a tool or an area is refused in the API's
 * words, shown on its page beside Delete. Back to the list.
 */
final readonly class DeleteCertification
{
    /** The form's name on its page. */
    public const string FORM = 'deleteCertification';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list, and the certification's page.
     * @param  AdminAnswers  $answers  On to the list once it is done.
     * @param  FormOutcome  $outcome  Back to its page with the refusal beside Delete, or on to the dialog.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): RedirectResponse
    {
        $deleted = $this->api->deleteCertification($certificationId);
        if ($deleted instanceof Refusal) {
            return $this->outcome->refused($request, $deleted, 'deleteCertification', self::FORM, $this->urls->route('admin.certifications.show', ['certificationId' => $certificationId]), ['certificationId' => $certificationId]);
        }

        return $this->answers->done($this->urls->route('admin.certifications.index'), $deleted->name.' deleted. It is kept on record with its holdings and is granted to nobody.');
    }
}
