<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RegistrationMessages;

use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationMessageReadMarks;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Mark the messages about a registration read (docs/design.md EVT-46): every message of its thread written up to
 * now is read by the caller's person, so the roster counts none of them as unread to them. Whoever reads the
 * thread marks it, as an instructor's teacher card does when they open it or reply. It sets a state, so a
 * repeat changes nothing more; an integration key that calls alone has no person, marks nothing and is answered
 * as one that did.
 */
final readonly class MarkRegistrationMessagesRead
{
    /**
     * @param  RegistrationMessageReadMarks  $marks  The read marks.
     */
    public function __construct(private RegistrationMessageReadMarks $marks) {}

    /**
     * Mark it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Registration  $registrationId  The registration the path names.
     */
    public function __invoke(Request $request, Registration $registrationId): null
    {
        $this->marks->markFor($registrationId, Caller::of($request)->personId);

        return null;
    }
}
