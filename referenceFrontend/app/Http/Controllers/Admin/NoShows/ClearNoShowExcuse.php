<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/noShows/registrations/{eventRegistrationId}/excuse`: Clear excuse, from the confirm box
 * of a no-show's row on a block's page or a person's page (`clearNoShowExcuse`, docs/design.md EVT-21).
 * The page it was sent from then says "Excuse cleared" once; a refusal is shown at its top in the
 * server's words. It goes with the registration's version tag as the page drew it ({@see RecordTags}).
 */
final readonly class ClearNoShowExcuse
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
     * @param  string  $eventRegistrationId  The no-show's registration.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $backTo = $this->forms->backTo($request, null);
        if ($this->access->knownNotPermitted('clearNoShowExcuse')) {
            return $this->outcome->notPermitted($request, NoShowForms::clearExcuse($eventRegistrationId), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearNoShowExcuse', NoShowForms::clearExcuse($eventRegistrationId), $backTo);
        }
        $cleared = $this->api->clearNoShowExcuse($eventRegistrationId, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearNoShowExcuse', NoShowForms::clearExcuse($eventRegistrationId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, NoShowHistory::PART);
    }
}
