<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/no-shows/{registrationBlockId}/approval`: Approve, from the confirm box of a block that
 * waits (`approveRegistrationBlock`, docs/design.md EVT-21), with the key the page drew. The block's page
 * then says "Block approved" once; a refusal is shown at its top in the server's words. It goes with the
 * block's version tag as the page drew it ({@see RecordTags}).
 */
final readonly class ApproveBlock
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
        if ($this->access->knownNotPermitted('approveRegistrationBlock')) {
            return $this->outcome->notPermitted($request, NoShowForms::APPROVE, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveRegistrationBlock', NoShowForms::APPROVE, $backTo);
        }
        $approved = $this->api->approveRegistrationBlock($registrationBlockId, $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveRegistrationBlock', NoShowForms::APPROVE, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowBlock::WHOLE);
    }
}
