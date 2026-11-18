<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/certifications/{certificationId}`: delete a certification (docs/design.md CERT-1,
 * deleteCertification), from the "are you sure" on its page. It is kept on record with its holdings, takes
 * no change and is granted to nobody. One still required by a tool or an area is refused in the API's
 * words, shown on its page. Back to the list.
 */
final readonly class DeleteCertification
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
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
            return $this->answers->actionRefused($deleted, 'deleteCertification', ['certificationId' => $certificationId], $request);
        }

        return $this->answers->done($this->urls->route('admin.certifications.index'), $deleted->name.' deleted. It is kept on record with its holdings and is granted to nobody.');
    }
}
