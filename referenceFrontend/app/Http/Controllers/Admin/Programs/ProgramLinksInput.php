<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\Program;
use App\ApiClient\SetProgramLinksRequest;
use App\ApiClient\SetProgramLinksRequestLinks;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Sessions\SessionLinkRows;
use Illuminate\Http\Request;

/**
 * The card Links of the program's page (docs/design.md EVT-11): the links the program lists of its own, which
 * every session of it shows after the program's documents, as the rows a session's links are drawn with
 * (events.linkRow, {@see SessionLinkRows}), with no limit on their count, beside the line of what the list was
 * drawn with ({@see DRAWN}), so that Save sends the list (`setProgramLinks`) only where it changed. A form that
 * sent no such line drew no card, or drew it disabled for a person who may not change the program, and sends
 * nothing of it: a card missing is never a list emptied.
 */
final readonly class ProgramLinksInput
{
    /** The field that carries what the list was drawn with ({@see SessionLinkRows::signature()}). */
    public const string DRAWN = 'linksDrawn';

    /** The name under which the words are kept where a new program's links were refused once it was made. */
    public const string NOT_SAVED = 'programLinksNotSaved';

    /**
     * The links to send: the rows sent, ordered as the server takes them, where the card was drawn and the
     * list differs from the one drawn. The rows are put back in the request in that order, so a refusal that
     * names a link by its place is drawn at that row.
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
     * The call's body: the list whole.
     *
     * @param  list<array{title: string, description: string, url: string, position: string}>  $rows  The rows to send ({@see toSet()}).
     */
    public static function toRequest(array $rows): SetProgramLinksRequest
    {
        return new SetProgramLinksRequest(array_map(static fn (array $row): SetProgramLinksRequestLinks => new SetProgramLinksRequestLinks(title: $row['title'], description: $row['description'], url: $row['url']), $rows));
    }

    /**
     * The rows the card draws, by their place, and what the list was drawn with: what was typed where the form
     * is drawn again with it, after a refusal or a press of Add or Remove with script off, and the program's
     * links otherwise; the line it was drawn with is the one sent where the form is drawn again from what was
     * sent with its tag ({@see RecordTags::keptFromSending()}), so a second press sends only what the person
     * changed, and the program's as it now stands otherwise.
     *
     * @param  Request  $request  The request for the form, with what the last sending of it left.
     * @param  Program  $program  The program as readProgram answered it; its links are null where it gave none.
     * @return array{rows: array<int, array{title: string, description: string, url: string, position: string}>, drawn: string}
     */
    public static function drawn(Request $request, Program $program): array
    {
        $sentDrawn = $request->old(self::DRAWN);
        $typed = is_string($sentDrawn);
        $sent = $request->old(SessionLinkRows::FIELD);
        $rows = $typed ? SessionLinkRows::ofSent(is_array($sent) ? $sent : []) : SessionLinkRows::ofLinks($program->links);

        return [
            'rows' => $rows,
            'drawn' => $typed && RecordTags::keptFromSending($request, CreateProgram::FORM) ? $sentDrawn : SessionLinkRows::signature(SessionLinkRows::ofLinks($program->links)),
        ];
    }

    /**
     * The rows a new program's form draws: what was typed where the form is drawn again with it, none
     * otherwise; it is drawn with no links, so any typed is sent once the program is made.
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

    /**
     * The words the program's page says, in a notice that stays, where it was just made and its links were
     * refused; null where they were not.
     *
     * @param  AdminFeedback  $feedback  Where they were kept.
     */
    public static function notSaved(AdminFeedback $feedback): ?string
    {
        $words = $feedback->kept(self::NOT_SAVED)['words'] ?? null;

        return is_string($words) ? $words : null;
    }

    /**
     * The words of that notice.
     *
     * @param  string  $words  The server's words for the links refused.
     */
    public static function notSavedWords(string $words): string
    {
        return 'The program was created. Its links were not saved: '.rtrim($words, '.').'. Add them on this page.';
    }
}
