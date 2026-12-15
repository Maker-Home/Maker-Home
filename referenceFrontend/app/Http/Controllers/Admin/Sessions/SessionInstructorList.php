<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionInstructor;
use App\ApiClient\SetSessionInstructorsRequest;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Changes who teaches a session (docs/design.md EVT-11, setSessionInstructors), for the Instructors card of
 * its page: it reads the session's instructors as they stand (readSession), changes the list as it is
 * asked, and sends it whole, in the order the server answered it. Each answer goes back to the session's
 * page, with the sentence for what was done or the refusal in the server's words at the card. It goes with
 * the session's version tag the form was drawn with ({@see RecordTags}), not the read's, so a list changed
 * since the page was drawn is refused and not changed unseen. For a session of a run, the list is set on this
 * session, this and following sessions, or all sessions of the run, as the form's choice sent it (EVT-15): this
 * session's list, changed, replaces each one's.
 */
final readonly class SessionInstructorList
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     * @param  OrganizationTime  $time  What the form's reader of its choices takes.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private OrganizationTime $time,
    ) {}

    /**
     * Read the list, change it and send it.
     *
     * @param  Request  $request  The form's request, with the tag it was drawn with.
     * @param  string  $sessionId  The session's id.
     * @param  \Closure(list<string>): list<string>  $change  The list of people's ids as it is to be, from the list as it stands.
     * @param  string  $parts  The parts the press redraws, the session's instructors among them.
     * @param  ?string  $refusedTo  The form's own page, where a refusal is drawn beside the form that sent it; null for the session's page.
     */
    public function change(Request $request, string $sessionId, \Closure $change, string $parts, ?string $refusedTo = null): RedirectResponse
    {
        $page = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]);
        $backTo = $refusedTo ?? $page;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setSessionInstructors', SessionInstructorCard::FORM, $backTo);
        }
        $range = (new SessionInput($request, $this->time))->range();
        if ($range instanceof Refusal) {
            return $this->outcome->refused($request, $range, 'setSessionInstructors', SessionInstructorCard::FORM, $backTo);
        }
        $managed = $this->pool->readSession($sessionId)->answer();
        if ($managed instanceof Refusal) {
            return $this->outcome->refused($request, $managed, 'readSession', SessionInstructorCard::FORM, $backTo);
        }
        $now = array_map(static fn (SessionInstructor $instructor): string => $instructor->id, $managed->instructors ?? []);
        $set = $this->api->setSessionInstructors($sessionId, new SetSessionInstructorsRequest($change($now), $range), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setSessionInstructors', SessionInstructorCard::FORM, $backTo);
        }

        return $this->outcome->shown($request, $page, $parts);
    }
}
