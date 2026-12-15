<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/instructors`: name one more person as an instructor of a session
 * (docs/design.md EVT-11, setSessionInstructors), from the form where a class chooses among its program's
 * instructors ({@see ShowChooseSessionInstructor}), or from Add on the page that finds a person, for an
 * session with no program; Add instructor in the head of the session's card Instructors opens either in a
 * modal. The person is added after those named already; one named already is left where they are. A
 * refusal is shown in the server's words: on the form that chooses, drawn again, where it came from
 * there ({@see FROM}), or else at the card.
 */
final readonly class AddSessionInstructor
{
    /** The form's field that names the person. */
    public const string PERSON = 'personId';

    /** The hidden field of the form that chooses among a class's program's instructors ({@see ShowChooseSessionInstructor}). */
    public const string FROM = 'from';

    /** Its value, which sends a refusal back to that form, drawn again in the modal. */
    public const string FROM_CHOICE = 'choice';

    /** What the page says once it is done. */
    public const string DONE = 'Instructor added.';

    /**
     * @param  SessionInstructorList  $list  Reads the list, changes it and sends it.
     * @param  UrlGenerator  $urls  The form that chooses, for its refusal.
     */
    public function __construct(
        private SessionInstructorList $list,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the person's id.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $personId = trim(FormInput::text($request, self::PERSON));

        $refusedTo = $request->input(self::FROM) === self::FROM_CHOICE ? $this->urls->route('admin.sessions.instructors.choose', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]) : null;

        return $this->list->change($request, $sessionId, static fn (array $now): array => in_array($personId, $now, true) ? $now : [...$now, $personId], ShowSession::INSTRUCTORS, $refusedTo);
    }
}
