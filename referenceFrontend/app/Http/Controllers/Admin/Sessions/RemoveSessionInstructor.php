<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/sessions/{sessionId}/instructors/{personId}`: take a person off a session's instructors
 * (docs/design.md EVT-11, setSessionInstructors), from the "are you sure" of Remove on their row of the
 * Instructors card: the list is sent without them. A refusal is shown at the card in the server's words.
 */
final readonly class RemoveSessionInstructor
{
    /** What the page says once it is done. */
    public const string DONE = 'Instructor removed.';

    /**
     * @param  SessionInstructorList  $list  Reads the list, changes it and sends it.
     */
    public function __construct(private SessionInstructorList $list) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, which carries nothing but its path.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $personId): RedirectResponse
    {
        return $this->list->change($request, $sessionId, static fn (array $now): array => array_values(array_filter($now, static fn (string $id): bool => $id !== $personId)), ShowSession::INSTRUCTORS);
    }
}
