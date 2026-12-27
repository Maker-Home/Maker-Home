<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Calendar\SessionToSign;
use App\Models\Sessions\Session;
use App\Services\Permissions\RecordPermissions;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionAgreementsInclude;
use App\Services\Sessions\SessionInstructors;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what a session asks to be signed (EVT-9, CNT-7), in order, each document once at its current version: where
 * it asks the agreements and is not held online, the agreements required for classes and events, then those its
 * place requires; then its program's documents that must be signed. It is given to every caller who may read the
 * session, as its read decides it: a draft and a private session are refused, naming the permission to read every
 * session, to every caller but one who reads every session and a person named to teach it. The session's read gives
 * the first page as an include, and the session's page and its form of who can come go on from its cursor.
 */
final readonly class ListSessionAgreements
{
    /**
     * @param  SessionAgreementsInclude  $agreements  The agreements, paged as the session's include pages them.
     * @param  ProgramAudiences  $audiences  Whether the caller reads every session.
     * @param  PersonRepository  $people  The person signed in.
     * @param  SessionInstructors  $instructors  Whether the person signed in is named to teach a draft or a private session.
     */
    public function __construct(
        private SessionAgreementsInclude $agreements,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private SessionInstructors $instructors,
    ) {}

    /**
     * One page of what the session asks to be signed.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Session  $sessionId  The session the path named.
     * @return Page<SessionToSign>|Refusal A refusal with code `permissionMissing` naming `events.session.view` for a
     *                                     draft or a private session, to a caller who does not read every session and
     *                                     is not named to teach it, or `invalidArgument` for a cursor this list did not
     *                                     give.
     */
    public function __invoke(PagedListRequest $request, Session $sessionId): Page|Refusal
    {
        $caller = Caller::of($request);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $hidden = $sessionId->published_at === null || $sessionId->private;
        if ($hidden && ! $this->audiences->readsEverySession($caller) && ($person === null || ! $this->instructors->isNamedOn($person->id, $sessionId->id))) {
            return RecordPermissions::notPermitted($request, Permission::EventsSessionView);
        }

        return $this->agreements->page($sessionId, $request->page());
    }
}
