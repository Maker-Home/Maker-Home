<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\Omitted;
use App\ApiClient\Session;
use App\ApiClient\SessionRange;
use App\ApiClient\SetSessionLinksRequest;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Sessions\SessionLinkRows;
use Illuminate\Http\Request;

/**
 * The group Links of the session's page (docs/design.md EVT-11): the session's own links as rows
 * (events.linkRow, {@see SessionLinkRows}), beside the line of what the list was drawn with ({@see DRAWN}), so
 * that Save sends the list (`setSessionLinks`) only where it changed. A form that sent no such line drew no
 * group, or drew it disabled for a person who may not set the links, and sends nothing of it: a group
 * missing is never a list emptied.
 */
final readonly class SessionLinksInput
{
    /** The field that carries what the list was drawn with ({@see SessionLinkRows::signature()}). */
    public const string DRAWN = 'linksDrawn';

    /** What "+ Add link" says where the session has as many as it may. */

    /**
     * The links to send: the rows sent, ordered as the server takes them, where the group was drawn and the
     * list differs from the one drawn. The rows are put back in the request in that order, so a refusal
     * that names a link by its place is drawn at that row.
     *
     * @param  Request  $request  The form's request.
     * @return ?list<array{title: string, description: string, url: string, position: string}> Null where there is nothing to send.
     */
    public static function toSet(Request $request): ?array
    {
        $drawn = FormInput::sent($request, self::DRAWN);
        if ($drawn === null) {
            return null;
        }
        $rows = SessionLinkRows::ordered(FormInput::group($request, SessionLinkRows::FIELD));
        if (hash_equals($drawn, SessionLinkRows::signature($rows))) {
            return null;
        }
        $request->merge([SessionLinkRows::FIELD => $rows]);

        return $rows;
    }

    /**
     * The call's body: the list whole, and the range chosen where it is not This session.
     *
     * @param  list<array{title: string, description: string, url: string, position: string}>  $rows  The rows to send ({@see toSet()}).
     * @param  SessionRange|Omitted  $range  The range the page's choice of Which sessions names; Omitted for a session of no run.
     */
    public static function toRequest(array $rows, SessionRange|Omitted $range): SetSessionLinksRequest
    {
        return new SetSessionLinksRequest(SessionLinkRows::toLinks($rows), $range === SessionRange::ThisSession ? Omitted::Field : $range);
    }

    /**
     * The rows the form draws, by their place, and what the list was drawn with: what was typed where the
     * form is drawn again with it, after a refusal or a press of Add or Remove with script off, and the
     * session's links otherwise; the line it was drawn with is the one sent where the form is drawn again
     * from what was sent with its tag ({@see RecordTags::keptFromSending()}), so a second press sends only
     * what the person changed, and the session's as it now stands otherwise.
     *
     * @param  Request  $request  The request for the form, with what the last sending of it left.
     * @param  Session  $session  The session as readSession answered it.
     * @return array{rows: array<int, array{title: string, description: string, url: string, position: string}>, drawn: string}
     */
    public static function drawn(Request $request, Session $session): array
    {
        $sentDrawn = $request->old(self::DRAWN);
        $typed = is_string($sentDrawn);
        $sent = $request->old(SessionLinkRows::FIELD);
        $rows = $typed ? SessionLinkRows::ofSent(is_array($sent) ? $sent : []) : SessionLinkRows::ofLinks($session->links);

        return [
            'rows' => $rows,
            'drawn' => $typed && RecordTags::keptFromSending($request, ChangeSession::FORM) ? $sentDrawn : SessionLinkRows::signature(SessionLinkRows::ofLinks($session->links)),
        ];
    }

    /**
     * The rows a new session's form draws: what was typed where the form is drawn again with it, none
     * otherwise; it is drawn with no links, so any typed is sent after the session is made.
     *
     * @param  Request  $request  The request for the form, with what the last sending of it left.
     * @return array{rows: array<int, array{title: string, description: string, url: string, position: string}>, drawn: string}
     */
    public static function drawnNew(Request $request): array
    {
        $sent = $request->old(SessionLinkRows::FIELD);

        return [
            'rows' => is_string($request->old(self::DRAWN)) ? SessionLinkRows::ofSent(is_array($sent) ? $sent : []) : [],
            'drawn' => SessionLinkRows::signature([]),
        ];
    }
}
