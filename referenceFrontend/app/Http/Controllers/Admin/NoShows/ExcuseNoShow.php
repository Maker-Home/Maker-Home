<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\ExcuseNoShowRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/no-shows/registrations/{registrationId}/excuse`: Excuse, from the box of a no-show's
 * row on a block's page or a person's page, or from an appeal's page (`excuseNoShow`, docs/design.md
 * EVT-21, EVT-22), with its reason. The page it was sent from then says "No-show excused" once, or on an
 * appeal's page that the appeal is granted by it; a refusal is shown at its top in the server's words. It
 * goes with the registration's version tag as the page drew it ({@see RecordTags}).
 */
final readonly class ExcuseNoShow
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  NoShowForms  $forms  Where the form goes back to.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private NoShowForms $forms,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the page it was sent from.
     * @param  string  $registrationId  The no-show's registration.
     */
    public function __invoke(Request $request, string $registrationId): RedirectResponse
    {
        $backTo = $this->forms->backTo($request, null);
        if ($this->access->knownNotPermitted('excuseNoShow')) {
            return $this->outcome->notPermitted($request, NoShowForms::excuse($registrationId), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'excuseNoShow', NoShowForms::excuse($registrationId), $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $excused = $reason === ''
            ? NoShowForms::noReason()
            : $this->api->excuseNoShow($registrationId, new ExcuseNoShowRequest($reason), $etag);
        if ($excused instanceof Refusal) {
            return $this->outcome->refused($request, $excused, 'excuseNoShow', NoShowForms::excuse($registrationId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, NoShowForms::grantsAppeal($request) ? ShowAppeal::WHOLE : NoShowHistory::PART);
    }
}
