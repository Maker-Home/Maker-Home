<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\SearchGroup;
use App\Http\Resources\Lists\ListNeighbor;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\Neighbors;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchSources;
use Illuminate\Http\Request;

/**
 * Where a result stands among its group's lines of a search (docs/design.md ADM-1, ADM-14), so that a
 * record's page opened from a search steps to the result before it and the result after it.
 *
 * The caller's list is exactly the lines {@see SearchResources::lines()} would give them, read to the
 * deepest a search reaches: the group is asked only where its source makes an ask for this caller and a
 * personal token its person narrowed was given the group's area (API-18), the engine is asked once for
 * the best {@see SearchResources::DEEPEST} documents, and every document found goes through the group's
 * final check in one read, in the engine's order. A place is a place among those lines and never in the
 * engine's order, so a document the check drops leaves no gap, and the neighbors never tell that a
 * record the caller may not be given was passed over.
 *
 * The caller is judged before anything is looked for: a personal token its person narrowed that was not
 * given the group's area, or a caller its source makes no ask for, is refused, naming the group's
 * every-record key. A group with no source is not found. The record itself goes through the same check in
 * that same read: the caller's own search is compared with the record, so where it gives no line the
 * answer is the one an id that names nothing is given ({@see RecordPermissions::asMissing()}). A record among the lines has the lines on either side.
 * One no longer among them keeps the place its link carried: the line before that place and the line now
 * at it, or the last line where the lines now end before it. A search answers no count, so there is no
 * place and no total.
 *
 * Its largest cost is one call to the engine, of three asks that together reach the best 250 documents,
 * and one batched read of the group's lines, for at most those 250 documents and the record.
 */
final readonly class SearchNeighbors
{
    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchEngine  $engine  The search engine.
     * @param  RecordPermissions  $records  Answers a record the search gives no line as an id of none.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchEngine $engine,
        private RecordPermissions $records,
    ) {}

    /**
     * The result's neighbors among the group's lines for the caller.
     *
     * @param  Request  $request  The call, past the step that resolved its path, which carries who searches.
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words typed, checked by the form request.
     * @param  PublicId  $resultId  The record the result names.
     * @param  int  $at  The place its link carried, from 1 to {@see SearchResources::DEEPEST}.
     * @return Neighbors<ListNeighbor>|Refusal A refusal with code `permissionMissing`, naming the group's
     *                                         every-record key, where the group is not asked for this
     *                                         caller; `notFound` for a group with no source; where the
     *                                         caller may not be given the record, the one an id of none is
     *                                         answered; `unavailable` when search is not set up or the
     *                                         engine cannot answer.
     */
    public function neighbors(Request $request, SearchGroup $group, string $words, PublicId $resultId, int $at): Neighbors|Refusal
    {
        $caller = Caller::of($request);
        if (! $this->engine->isSetUp()) {
            return NoSearchEngine::refusal();
        }
        $source = $this->sources->source($group);
        if ($source === null) {
            return StandardRefusals::notFound();
        }
        // A personal token its person narrowed is asked only the groups of the areas it was given (API-18).
        if (! TokenChoice::isGrantedInAreaOf($caller, ...$source->permissions())) {
            return RecordPermissions::notPermitted($request, $source->permissions()[0]);
        }
        $asks = [];
        for ($offset = 0; $offset < SearchResources::DEEPEST; $offset += SearchQuery::MOST_LIMIT) {
            $ask = $source->getQuery($caller, $words, min(SearchQuery::MOST_LIMIT, SearchResources::DEEPEST - $offset), $offset);
            if ($ask === null) {
                return RecordPermissions::notPermitted($request, $source->permissions()[0]);
            }
            $asks[] = $ask;
        }
        $found = $this->engine->search($asks);
        if ($found instanceof Refusal) {
            return self::notWorking();
        }
        $hits = [];
        foreach ($found as $one) {
            if (! $one instanceof SearchFound) {
                return self::notWorking();
            }
            foreach ($one->hits as $hit) {
                $hits[$hit->id] ??= $hit;
            }
            if (! $one->more) {
                break;
            }
        }
        $order = array_flip(array_map(strval(...), array_keys($hits)));
        if (! isset($hits[$resultId->value])) {
            // The record is read through the same check, with no words matched, in the same read.
            $hits[$resultId->value] = new SearchHit($resultId->value);
        }
        $lines = [];
        $record = null;
        foreach ($source->listLines($caller, array_values($hits)) as $line) {
            if ($line->id === $resultId->value) {
                $record = $line;
            }
            if (isset($order[$line->id]) && ! isset($lines[$line->id])) {
                $lines[$line->id] = $line;
            }
        }
        if ($record === null) {
            return $this->records->asMissing($request, 'resultId');
        }
        uksort($lines, static fn (int|string $one, int|string $other): int => $order[(string) $one] <=> $order[(string) $other]);
        $lines = array_values($lines);
        $place = array_search($record->id, array_map(static fn (SearchResult $line): string => $line->id, $lines), true);
        if (is_int($place)) {
            return new Neighbors(self::neighbor($lines[$place - 1] ?? null), self::neighbor($lines[$place + 1] ?? null), null, null, false, true);
        }
        $before = min($at - 1, count($lines));

        return new Neighbors(self::neighbor($lines[$before - 1] ?? null), self::neighbor($lines[$before] ?? null), null, null, false, false);
    }

    /**
     * A line as a neighbor: its record's id, and its title as plain text, the marks of matched words taken off.
     *
     * @param  ?SearchResult  $line  The line; null for none.
     *
     * @throws \LogicException When the line's id is not a public id, which a source's documents always are.
     */
    private static function neighbor(?SearchResult $line): ?ListNeighbor
    {
        if ($line === null) {
            return null;
        }
        $id = PublicId::fromText($line->id);
        if ($id instanceof Refusal) {
            throw new \LogicException('A line of a search names its record by the record\'s public id.');
        }

        return new ListNeighbor($id, $line->title->text);
    }

    /**
     * The refusal of a search the engine could not answer, in the words of every search.
     */
    private static function notWorking(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, SearchResources::NOT_WORKING, 'The search engine could not answer now; try again shortly.');
    }
}
