<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/publication`: publish a session, so it is on the calendar for everyone it
 * is for (publishSession, docs/design.md W-39 step 7; decision 16 of the sessions plan). A session that lacks
 * what publishing needs is refused with what it lacks, which its page then lists in the server's words.
 * A published session is never taken back. The box carries an idempotency key, so a second press publishes
 * once. It goes with the session's version tag the box was drawn with ({@see RecordTags}).
 */
final readonly class PublishSession
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The session's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Publish it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $page = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'publishSession', ShowSession::PUBLISH_FORM, $page);
        }
        $published = $this->api->publishSession($sessionId, $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishSession', ShowSession::PUBLISH_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Session published');
    }
}
