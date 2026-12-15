<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelSessionRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/cancellation`: cancel a session, with the reason people will read
 * (cancelSession, docs/design.md EVT-8; decision 17 of the sessions plan). It frees its area; a published
 * one stays on the calendar, marked canceled with the reason, until it is over. The box carries an
 * idempotency key, so a second press cancels once. It goes with the session's version tag the box was drawn
 * with ({@see RecordTags}), so a session changed since it was shown is not canceled unseen. For a session
 * of a run, the box's choice says which of its sessions are canceled (EVT-15): this session, this and
 * following sessions, or all sessions of the run, sent as `range`; a session of no run sends none.
 */
final readonly class CancelSession
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Handed to the form's reader.
     * @param  UrlGenerator  $urls  The session's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The box's form, with the reason.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $page = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelSession', ShowSession::CANCEL_FORM, $page);
        }
        $range = (new SessionInput($request, $this->time))->range();
        $canceled = $range instanceof Refusal ? $range : $this->api->cancelSession($sessionId, new CancelSessionRequest(FormInput::text($request, 'reason'), $range), $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelSession', ShowSession::CANCEL_FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowSession::SAVED);
    }
}
