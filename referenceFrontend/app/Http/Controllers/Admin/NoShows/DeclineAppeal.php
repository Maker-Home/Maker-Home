<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\DeclineNoShowAppealRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/no-shows/appeals/{noShowAppealId}/decline`: Decline, from the box on an appeal's page
 * (`declineNoShowAppeal`, docs/design.md EVT-22), with its reason and the form's idempotency key, so a
 * second press declines once. The page then says "The appeal was declined." once; a reason left empty is
 * refused there and never sent, and a refusal of the server is shown under the page's head in its words. It
 * goes with the appeal's version tag as its page read it ({@see RecordTags}).
 */
final readonly class DeclineAppeal
{
    /** What the page says once the appeal is declined. */
    public const string DONE = 'The appeal was declined.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The appeal's page.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the reason and its idempotency key.
     * @param  string  $noShowAppealId  The appeal.
     */
    public function __invoke(Request $request, string $noShowAppealId): RedirectResponse
    {
        $backTo = NoShowForms::asOpened($request, $this->urls->route('admin.noShows.appeal', ['noShowAppealId' => $noShowAppealId]));
        if ($this->access->knownNotPermitted('declineNoShowAppeal')) {
            return $this->outcome->notPermitted($request, NoShowForms::DECLINE_APPEAL, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'declineNoShowAppeal', NoShowForms::DECLINE_APPEAL, $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $declined = $reason === ''
            ? NoShowForms::noReason()
            : $this->api->declineNoShowAppeal($noShowAppealId, new DeclineNoShowAppealRequest($reason), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($declined instanceof Refusal) {
            return $this->outcome->refused($request, $declined, 'declineNoShowAppeal', NoShowForms::DECLINE_APPEAL, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowAppeal::WHOLE);
    }
}
