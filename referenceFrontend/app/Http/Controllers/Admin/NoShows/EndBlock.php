<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\EndRegistrationBlockRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/noShows/{registrationBlockId}/end`: End block, from the box of a block that holds, on its
 * page, on a row of the person's page or on an appeal's page (`endRegistrationBlock`, docs/design.md
 * EVT-21, EVT-22), with its reason. The page it was sent from then says "Block ended" once, or on an
 * appeal's page that the appeal is granted by it; a refusal is shown at its top in the server's words. It
 * goes with the block's version tag as the page drew it ({@see RecordTags}).
 */
final readonly class EndBlock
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
     * @param  Request  $request  The form's request.
     * @param  string  $registrationBlockId  The block.
     */
    public function __invoke(Request $request, string $registrationBlockId): RedirectResponse
    {
        $backTo = $this->forms->backTo($request, $registrationBlockId);
        if ($this->access->knownNotPermitted('endRegistrationBlock')) {
            return $this->outcome->notPermitted($request, NoShowForms::end($registrationBlockId), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endRegistrationBlock', NoShowForms::end($registrationBlockId), $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $ended = $reason === ''
            ? NoShowForms::noReason()
            : $this->api->endRegistrationBlock($registrationBlockId, new EndRegistrationBlockRequest($reason), $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endRegistrationBlock', NoShowForms::end($registrationBlockId), $backTo);
        }

        return $this->outcome->done($request, $backTo, NoShowForms::grantsAppeal($request) ? 'The block was ended, so the appeal is granted.' : 'Block ended');
    }
}
