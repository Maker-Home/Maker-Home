<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/profile-fields/{profileFieldKey}`: delete a profile field, sent from the "are you sure" box
 * in its page's More (MEM-13).
 *
 * Every person's value of it goes with it, and the page it goes on to says how many (R480): the page the
 * field's page was opened from, or the list of fields, without it. The box carries the field's name as the
 * page drew it, for that sentence alone. It goes with the field's version tag as the page drew it. A
 * refusal comes back to the field's page, keeping the page it was opened from, in the API's words.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RetireProfileField
{
    /** The name its version tag is drawn under. */
    public const string FORM = 'retireProfileField';

    /**
     * @param  UrlGenerator  $urls  The field's page and the list.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, with the field's `name`.
     * @param  string  $profileFieldKey  The field's key, from the path.
     */
    public function __invoke(Request $request, string $profileFieldKey): RedirectResponse
    {
        $backTo = $this->urls->route('admin.profileFields.show', ['profileFieldKey' => $profileFieldKey, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('retireProfileField', $request, $backTo);
        }
        $retired = $this->api->retireProfileField($profileFieldKey, $etag);
        if ($retired instanceof Refusal) {
            return $this->responses->actionRefused($retired, 'retireProfileField', ['profileFieldKey' => $profileFieldKey], $request, $backTo);
        }

        return $this->responses->to($this->urls->to(OpenedFrom::afterGone($request, $this->urls->route(ProfileFieldList::ROUTE, [], false))));
    }
}
