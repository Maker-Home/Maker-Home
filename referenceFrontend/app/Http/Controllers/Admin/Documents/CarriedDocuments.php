<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\DocumentList;
use App\ApiClient\DocumentSummary;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The documents a course or a certification carries, as the group Documents of its Edit draws them
 * (docs/design.md CNT-7, changeCourse, changeCertification): the group ticks every document not deleted
 * that the caller may read (listDocuments), those the record carries first, in its order, and the rest by
 * title, each ticked one with its position (1, 2, …). The ticked ones go whole, ordered by the positions
 * sent ({@see sent()}), as one more field of the record's change, and only where they differ from what the
 * group was drawn with ({@see toSend()}). After a refusal the ticks and positions sent are drawn back, the
 * ticked ones first in the order they were sent, so a refusal the server gives for one of them, by its
 * place in the list, stands beside it. Who may choose which, and how many, is the server's to answer.
 */
final readonly class CarriedDocuments
{
    /** The field of the documents ticked, as the operations name it. */
    public const string FIELD = 'documentIds';

    /** The group of fields of each document's position, by the document's id. */
    public const string POSITIONS = 'documentPositions';

    /** The hidden field that says the group was drawn, so that a form sent with nothing ticked is told from one never sent. */
    public const string DRAWN = 'documentIdsDrawn';

    /** The hidden field that carries the documents the group was drawn with, in their order, each id once, by a space. */
    public const string CARRIED = 'documentIdsCarried';

    /** The most documents a course or a certification carries, which the form says. */
    public const int MOST = 20;

    /** The most documents one call of the list asks for: the largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages of the list the form reads. */
    private const int MOST_PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the form shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The first page of the documents, added to the request's pool, as {@see rows()} reads it.
     *
     * @return PendingCall<DocumentList>
     */
    public function askFirstPage(): PendingCall
    {
        return $this->pool->listDocuments(limit: self::PAGE);
    }

    /**
     * The form's rows, each a document with whether it is ticked and its position, or the list's refusal.
     * The position of a ticked one is its place among the ticked ones (1, 2, …), and an unticked one has
     * none; after a refusal each is the position that was sent. A document left out is drawn only where it is
     * ticked, as a certification leaves out what an area requires (ACC-30, CERT-15).
     *
     * @param  list<DocumentSummary>  $carried  The documents the record carries, in its order.
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  ?PendingCall<DocumentList>  $first  The first page of the documents, asked ({@see askFirstPage()}); null to read it here.
     * @param  list<string>  $leftOut  The ids of the documents not offered unless they are ticked.
     * @return list<array{id: string, title: string, mustBeSigned: bool, chosen: bool, position: string}>|ShownRefusal
     */
    public function rows(array $carried, Request $request, ?PendingCall $first = null, array $leftOut = []): array|ShownRefusal
    {
        $listed = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $read = $page === 0 && $first !== null ? $first->answer() : $this->pool->listDocuments(cursor: $cursor, limit: self::PAGE)->answer();
            if ($read instanceof Refusal) {
                return $this->refusals->forPerson($read, 'listDocuments');
            }
            foreach ($read->items as $document) {
                if ($document->retiredAt === null) {
                    $listed[$document->id] = ['id' => $document->id, 'title' => $document->title, 'mustBeSigned' => $document->signing !== null];
                }
            }
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        $known = $listed;
        foreach ($carried as $document) {
            $known[$document->id] ??= ['id' => $document->id, 'title' => $document->title, 'mustBeSigned' => $document->mustBeSigned];
        }
        $positionsBefore = self::positionsBefore($request);
        $chosen = self::sentBefore($request, $positionsBefore) ?? array_map(static fn (DocumentSummary $document): string => $document->id, $carried);
        $rows = [];
        foreach ($chosen as $id) {
            if (isset($known[$id])) {
                $rows[$id] = $known[$id] + ['chosen' => true, 'position' => $positionsBefore[$id] ?? (string) (count($rows) + 1)];
            }
        }
        foreach ($listed as $id => $document) {
            if (! isset($rows[$id]) && ! in_array((string) $id, $leftOut, true)) {
                $rows[$id] = $document + ['chosen' => false, 'position' => $positionsBefore[$id] ?? ''];
            }
        }

        return array_values($rows);
    }

    /**
     * The text the group carries of the documents the record carries, in their order ({@see CARRIED}).
     *
     * @param  list<DocumentSummary>  $carried  The documents the record carries, in its order.
     */
    public static function carried(array $carried): string
    {
        return implode(' ', array_map(static fn (DocumentSummary $document): string => $document->id, $carried));
    }

    /**
     * A course's rows without its agreements, which its page draws as the line Agreements required (a line
     * of pills that sends the same field, docs/design.md EVT-1): the documents that must be signed are left
     * out of the group, and where one was, the others ticked are numbered again, 1, 2, …, in their order. The agreements,
     * sent with no position, follow the documents numbered in the order their pills stand ({@see ordered()}).
     *
     * @param  list<array{id: string, title: string, mustBeSigned: bool, chosen: bool, position: string}>|ShownRefusal  $rows  The rows ({@see rows()}).
     * @param  list<DocumentSummary>  $carried  The documents the course carries, whose agreements the course's read names as such.
     * @return list<array{id: string, title: string, mustBeSigned: bool, chosen: bool, position: string}>|ShownRefusal
     */
    public static function withoutAgreements(array|ShownRefusal $rows, array $carried): array|ShownRefusal
    {
        $agreements = array_map(static fn (DocumentSummary $document): string => $document->id, array_filter($carried, static fn (DocumentSummary $document): bool => $document->mustBeSigned));

        if ($rows instanceof ShownRefusal) {
            return $rows;
        }
        $kept = array_values(array_filter($rows, static fn (array $row): bool => ! $row['mustBeSigned'] && ! in_array($row['id'], $agreements, true)));
        if (count($kept) === count($rows)) {
            return $kept;
        }
        $place = 0;
        foreach ($kept as $at => $row) {
            if ($row['chosen']) {
                $place++;
                $kept[$at]['position'] = (string) $place;
            }
        }

        return $kept;
    }

    /**
     * The text the group carries of the documents a course carries, where its agreements stand apart
     * ({@see withoutAgreements()}): the others in their order, then the agreements in theirs, which is the
     * order such a form sends them in when nothing of them changed.
     *
     * @param  list<DocumentSummary>  $carried  The documents the course carries, in its order.
     */
    public static function carriedApart(array $carried): string
    {
        $others = array_values(array_filter($carried, static fn (DocumentSummary $document): bool => ! $document->mustBeSigned));
        $agreements = array_values(array_filter($carried, static fn (DocumentSummary $document): bool => $document->mustBeSigned));

        return self::carried([...$others, ...$agreements]);
    }

    /**
     * The documents to send with the record's change: those ticked, ordered as {@see sent()} says, where the
     * group was drawn and they are other than it was drawn with, in which or in their order; null where the
     * group was not drawn, as where the list could not be read, or nothing of it changed.
     *
     * @param  Request  $request  The form.
     * @return ?list<string>
     */
    public static function toSend(Request $request): ?array
    {
        if (! $request->request->has(self::DRAWN)) {
            return null;
        }
        $sent = self::sent($request);

        return implode(' ', $sent) === FormInput::text($request, self::CARRIED) ? null : $sent;
    }

    /**
     * The documents ticked, each once, ordered by the positions sent, the lowest first. A ticked one with no
     * position, or one that is not a whole number, goes after those numbered, in the order drawn, and equal
     * positions keep the order drawn.
     *
     * @param  Request  $request  The form.
     * @return list<string>
     */
    public static function sent(Request $request): array
    {
        return self::ordered(FormInput::values($request, self::FIELD), FormInput::named($request, self::POSITIONS));
    }

    /**
     * Records ticked, each once, ordered by their positions as {@see sent()} says: the documents here, and
     * the Store items a course or an event lists ({@see ListedItemsChoice}).
     *
     * @param  list<string>  $ticked  The records ticked, in the order drawn.
     * @param  array<string, string>  $positions  The position typed for each record, by its id.
     * @return list<string>
     */
    public static function ordered(array $ticked, array $positions): array
    {
        $rows = [];
        foreach (array_values(array_unique($ticked)) as $id) {
            $position = filter_var($positions[$id] ?? '', FILTER_VALIDATE_INT);
            $rows[] = ['id' => $id, 'position' => is_int($position) ? $position : null];
        }
        usort($rows, static fn (array $one, array $other): int => match (true) {
            $one['position'] === null && $other['position'] === null => 0,
            $one['position'] === null => 1,
            $other['position'] === null => -1,
            default => $one['position'] <=> $other['position'],
        });

        return array_column($rows, 'id');
    }

    /**
     * The documents ticked when the form was last sent and refused, in the order they were sent; null where
     * it was not.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  array<string, string>  $positions  The positions sent then, by the document's id.
     * @return ?list<string>
     */
    private static function sentBefore(Request $request, array $positions): ?array
    {
        if (! $request->hasSession() || $request->old(self::DRAWN) === null) {
            return null;
        }
        $old = $request->old(self::FIELD);

        return self::ordered(is_array($old) ? array_values(array_filter($old, is_string(...))) : [], $positions);
    }

    /**
     * The positions sent when the form was last sent and refused, by the document's id; empty where it was
     * not.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return array<string, string>
     */
    private static function positionsBefore(Request $request): array
    {
        if (! $request->hasSession() || $request->old(self::DRAWN) === null) {
            return [];
        }
        $old = $request->old(self::POSITIONS);
        $positions = [];
        foreach (is_array($old) ? $old : [] as $id => $position) {
            if (is_string($position)) {
                $positions[(string) $id] = $position;
            }
        }

        return $positions;
    }
}
