<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\EventRange;
use App\ApiClient\Omitted;
use App\ApiClient\SetEventLinksRequest;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Events\EventLinkRows;
use Illuminate\Http\Request;

/**
 * The group Links of the event's page (docs/design.md EVT-11): the event's own links as rows
 * (events.linkRow, {@see EventLinkRows}), beside the line of what the list was drawn with ({@see DRAWN}), so
 * that Save sends the list (`setEventLinks`) only where it changed. A form that sent no such line drew no
 * group, or drew it disabled for a person who may not set the links, and sends nothing of it: a group
 * missing is never a list emptied.
 */
final readonly class EventLinksInput
{
    /** The field that carries what the list was drawn with ({@see EventLinkRows::signature()}). */
    public const string DRAWN = 'linksDrawn';

    /** What "+ Add link" says where the event has as many as it may. */
    public const string MOST_WORDS = 'An event can have 20 links at most.';

    /**
     * The links to send: the rows sent, ordered as the server takes them, where the group was drawn and the
     * list differs from the one drawn. The rows are put back in the request in that order, so a refusal
     * that names a link by its place is drawn at that row.
     *
     * @param  Request  $request  The form's request.
     * @return ?list<array{title: string, url: string, position: string}> Null where there is nothing to send.
     */
    public static function toSet(Request $request): ?array
    {
        $drawn = FormInput::sent($request, self::DRAWN);
        if ($drawn === null) {
            return null;
        }
        $rows = EventLinkRows::ordered(FormInput::group($request, EventLinkRows::FIELD));
        if (hash_equals($drawn, EventLinkRows::signature($rows))) {
            return null;
        }
        $request->merge([EventLinkRows::FIELD => $rows]);

        return $rows;
    }

    /**
     * The call's body: the list whole, and the range chosen where it is not This event.
     *
     * @param  list<array{title: string, url: string, position: string}>  $rows  The rows to send ({@see toSet()}).
     * @param  EventRange|Omitted  $range  The range the page's choice of Which events names; Omitted for an event of no run.
     */
    public static function toRequest(array $rows, EventRange|Omitted $range): SetEventLinksRequest
    {
        return new SetEventLinksRequest(EventLinkRows::toLinks($rows), $range === EventRange::ThisEvent ? Omitted::Field : $range);
    }

    /**
     * The rows the form draws, by their place, and what the list was drawn with: what was typed where the
     * form is drawn again with it, after a refusal or a press of Add or Remove with script off, and the
     * event's links otherwise; the line it was drawn with is the one sent where the form is drawn again
     * from what was sent with its tag ({@see RecordTags::keptFromSending()}), so a second press sends only
     * what the person changed, and the event's as it now stands otherwise.
     *
     * @param  Request  $request  The request for the form, with what the last sending of it left.
     * @param  CalendarEvent  $event  The event as readEvent answered it.
     * @return array{rows: array<int, array{title: string, url: string, position: string}>, drawn: string}
     */
    public static function drawn(Request $request, CalendarEvent $event): array
    {
        $sentDrawn = $request->old(self::DRAWN);
        $typed = is_string($sentDrawn);
        $sent = $request->old(EventLinkRows::FIELD);
        $rows = $typed ? EventLinkRows::ofSent(is_array($sent) ? $sent : []) : EventLinkRows::ofLinks($event->links);

        return [
            'rows' => $rows,
            'drawn' => $typed && RecordTags::keptFromSending($request, ChangeEvent::FORM) ? $sentDrawn : EventLinkRows::signature(EventLinkRows::ofLinks($event->links)),
        ];
    }

    /**
     * The rows a new event's form draws: what was typed where the form is drawn again with it, none
     * otherwise; it is drawn with no links, so any typed is sent after the event is made.
     *
     * @param  Request  $request  The request for the form, with what the last sending of it left.
     * @return array{rows: array<int, array{title: string, url: string, position: string}>, drawn: string}
     */
    public static function drawnNew(Request $request): array
    {
        $sent = $request->old(EventLinkRows::FIELD);

        return [
            'rows' => is_string($request->old(self::DRAWN)) ? EventLinkRows::ofSent(is_array($sent) ? $sent : []) : [],
            'drawn' => EventLinkRows::signature([]),
        ];
    }
}
