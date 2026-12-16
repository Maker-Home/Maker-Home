<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\DeclineRegistrationBlockRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/no-shows/{registrationBlockId}/decline`: Decline, from the box of a block that waits
 * (`declineRegistrationBlock`, docs/design.md EVT-21), with its reason and the key the page drew. The
 * block's page then says "Block declined" once; a refusal is shown at its top in the server's words. It goes
 * with the block's version tag as the page drew it ({@see RecordTags}).
 */
final readonly class DeclineBlock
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
        if ($this->access->knownNotPermitted('declineRegistrationBlock')) {
            return $this->outcome->notPermitted($request, NoShowForms::DECLINE, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'declineRegistrationBlock', NoShowForms::DECLINE, $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $declined = $reason === ''
            ? NoShowForms::noReason()
            : $this->api->declineRegistrationBlock($registrationBlockId, new DeclineRegistrationBlockRequest($reason), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($declined instanceof Refusal) {
            return $this->outcome->refused($request, $declined, 'declineRegistrationBlock', NoShowForms::DECLINE, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowBlock::WHOLE);
    }
}
