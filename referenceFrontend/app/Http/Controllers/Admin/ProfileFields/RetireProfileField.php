<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ProfileFieldWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/profileFields/{profileFieldKey}`: delete a profile field (docs/design.md MEM-13,
 * retireProfileField), sent from the "are you sure" box in its page's More. Every person's value of it goes
 * with it, and the page it goes on to says how many (R480): where the page was opened from, or the list of
 * fields, which no longer shows it ({@see OpenedFrom::afterGone()}). The box carries the field's name as the
 * page drew it, for that sentence alone. It goes with the field's version tag as the page drew it
 * ({@see RecordTags}). A refusal comes back to the field's page, keeping where it was opened from, in the
 * API's words.
 */
final readonly class RetireProfileField
{
    /** The name its version tag is drawn under. */
    public const string FORM = 'retireProfileField';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The field's page and the list.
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
     * @param  Request  $request  The box's form, with the field's `name`.
     * @param  string  $profileFieldKey  The field's key, from the path.
     */
    public function __invoke(Request $request, string $profileFieldKey): RedirectResponse
    {
        $backTo = $this->urls->route('admin.profileFields.show', ['profileFieldKey' => $profileFieldKey, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('retireProfileField', $request, $backTo);
        }
        $retired = $this->api->retireProfileField($profileFieldKey, $etag);
        if ($retired instanceof Refusal) {
            return $this->answers->actionRefused($retired, 'retireProfileField', ['profileFieldKey' => $profileFieldKey], $request, $backTo);
        }

        return $this->answers->done($this->urls->to(OpenedFrom::afterGone($request, $this->urls->route(ProfileFieldList::ROUTE, [], false))), ProfileFieldWords::deleted(FormInput::text($request, 'name'), $retired->valuesRemoved));
    }
}
