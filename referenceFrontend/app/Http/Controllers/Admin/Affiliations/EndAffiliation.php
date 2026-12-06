<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiClient;
use App\ApiClient\EndAffiliationRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/affiliations/{affiliationId}/end`: end an affiliation for a lower price early, with a reason
 * (docs/design.md MEM-23, endAffiliation). From today its holder's lower price no longer applies. It goes with
 * the version tag of the affiliation as its form drew it ({@see RecordTags}). A refusal goes back to the form in
 * the server's words; a save redraws the Affiliations card of the person's page.
 */
final readonly class EndAffiliation
{
    /** The form's name on its page. */
    public const string FORM = 'endAffiliation';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with `reason`.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $affiliationId  The affiliation's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $affiliationId): RedirectResponse
    {
        $form = $this->urls->route('admin.people.affiliations.end', ['personId' => $personId, 'affiliationId' => $affiliationId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endAffiliation', self::FORM, $form);
        }
        $ended = $this->api->endAffiliation($personId, $affiliationId, new EndAffiliationRequest(FormInput::text($request, 'reason')), $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endAffiliation', self::FORM, $form);
        }

        return $this->outcome->shown($request, $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]), ShowPerson::AFFILIATIONS);
    }
}
