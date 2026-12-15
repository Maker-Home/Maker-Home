<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use App\Support\Sessions\CalendarViewer;
use App\Support\Sessions\SessionsForMembers;

/**
 * Whether a caller of the calendar is in the audience of the sessions for members (docs/design.md EVT-2,
 * PRM-11; decisions 12 to 14 of the plan): one ask of the permission function for the call, through the
 * relationship `audience` by the key `events.session.mine.view`, as a page's audience is asked. Nothing here
 * works out who is a member or reads a token's scope: a token whose scope reaches nobody else, and a
 * link's token that names no person, are answered as the permission function answers them, which is as a
 * visitor. A caller with no token, a key alone among them, is never asked about: it is a visitor, and is
 * answered here the refusal the permission function gives, in the same words.
 */
final readonly class ProgramAudiences
{
    /**
     * @param  Authorizer  $permissions  The one permission function.
     * @param  RecordAuthorization  $authorization  The same function's questions that stamp no use.
     */
    public function __construct(private Authorizer $permissions, private RecordAuthorization $authorization) {}

    /**
     * Who the caller is to the calendar on this call.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function viewerOf(Caller $caller): CalendarViewer
    {
        $members = new SessionsForMembers;
        if (! $caller->hasToken()) {
            return new CalendarViewer(self::outside($members));
        }
        $result = $this->permissions->checkRecord($caller, Permission::EventsSessionMineView, $members);

        return new CalendarViewer($result === true ? null : ($result->code === RefusalCode::AudienceExcludes ? $result : self::outside($members)));
    }

    /**
     * Whether the caller reads every session, as the admins who run sessions do (docs/design.md ADM-1, EVT-26,
     * API-18, API-25): the one place it is asked, for the read and the list of sessions alike. They hold the
     * permission to read every session for every record, live now, by a role or a key's grant, and their
     * credential reaches what it gives: a personal token of everything does, and a narrowed one given the
     * events area; a link's token, issued for one record, never does. Such a caller is answered every session
     * whole, drafts and private ones included, with the facts that manage it.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEverySession(Caller $caller): bool
    {
        if ($caller->isNobody() || ! TokenChoice::admits($caller, Permission::EventsSessionView, false)) {
            return false;
        }

        // Asked without stamping a use: only giving what no other caller is given stamps it (PRM-8).
        return $this->authorization->checkAllRecordsUnstamped($caller, Permission::EventsSessionView) === true;
    }

    /**
     * Whether the caller reads every session ({@see readsEverySession()}) and is given by it what no other caller
     * would be, such as a draft's picture: then the use of what gives it is stamped (PRM-8).
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEverySessionInUse(Caller $caller): bool
    {
        return $this->readsEverySession($caller) && $this->permissions->checkAllRecords($caller, Permission::EventsSessionView) === true;
    }

    /**
     * Stamp the role that reads every session as used where the answer gives the caller a session they would
     * not otherwise have been given, a draft or a private one (PRM-8), once for the answer. The facts that
     * manage a session, given on one the caller would have been given anyway, stamp nothing: deciding what an
     * answer shows is no use of a role.
     *
     * @param  Caller  $caller  Who is calling, who reads every session ({@see readsEverySession()}).
     * @param  list<Session>  $sessions  The sessions the answer gives.
     */
    public function stampWhereHidden(Caller $caller, array $sessions): void
    {
        foreach ($sessions as $session) {
            if ($session->published_at === null || $session->private) {
                $this->permissions->checkAllRecords($caller, Permission::EventsSessionView);

                return;
            }
        }
    }

    /**
     * The refusal of a session for members to a caller outside the audience, as the permission function
     * words it.
     *
     * @param  SessionsForMembers  $members  The audience.
     */
    private static function outside(SessionsForMembers $members): Refusal
    {
        $audience = $members->audience();

        return new Refusal(RefusalCode::AudienceExcludes, "This is for {$audience->key->words()}.", "The record is for the set {$audience->key->value}, and the caller is not in it.", audience: $audience);
    }
}
