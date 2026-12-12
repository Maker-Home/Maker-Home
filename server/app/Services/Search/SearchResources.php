<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\Search\SearchEngine;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\SearchGroup;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchGroupPage;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchResultPage;
use App\Support\Search\SearchSources;
use Psr\Log\LoggerInterface;

/**
 * Answers a search (docs/design.md ADM-13, D212, SEC-48): the one place both operations of search are
 * answered, so a result never shows what the caller could not read through the operation that owns it.
 *
 * Only the server asks the engine. A group is asked only where its source makes an ask for this caller,
 * which it makes only for a caller who may list its records, with the fields that caller may search and
 * the conditions that hold what the caller may see; the words typed travel apart from them. From the
 * engine it takes ids and the words that matched, and nothing else: each source then reads those records
 * through the reader its own operation uses, as this caller, and a record that reader would not give
 * makes no line. So a document that is stale or wrong shows nothing.
 *
 * One group's page reads the group whole, to its {@see DEEPEST}th document, in at most three asks of the
 * engine, checks every document found, and only then cuts the page from the lines that passed (API-5): so
 * every page but the last is full, and a cursor always leads to a line. Its total, where asked for, is the
 * count of those lines, and that it is more is the engine's fact, before the check, that it holds hits past
 * the {@see DEEPEST}th place. The
 * search across groups asks the engine once for every group's first page and {@see LOOKAHEAD} more, and
 * gives a cursor only where one of those further documents passed the same check; where the check leaves
 * that page short and the engine holds more, it reads on before it says there is no more. No search
 * reaches past the {@see DEEPEST}th document of the engine's order. Every group's first page is one call
 * to the engine, held to the search's own limit, and one batched read for each group that found
 * something: those are its largest cost.
 *
 * Where search is not set up, or with the engine down, both answer `unavailable` in a plain sentence,
 * and nothing else notices.
 */
final readonly class SearchResources
{
    /** How many documents beyond a group's first page the search across groups asks for, to tell whether a further line exists. */
    public const int LOOKAHEAD = 3;

    /** The deepest place in the engine's order a search reaches: no line is given past it. */
    public const int DEEPEST = SearchQuery::MOST_OFFSET;

    /** How many documents each further window asks for where the search across groups reads on past documents the check dropped. */
    public const int READ_ON = 50;

    /** What a person reads while the engine cannot answer. */
    public const string NOT_WORKING = 'Search is not working right now. Every list still has its own filter.';

    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchEngine  $engine  The search engine.
     * @param  CursorPager  $pager  Pages a group's lines, held whole.
     * @param  LoggerInterface  $log  Where an ask that failed alone is noted.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchEngine $engine,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * Every group's first page of lines, in the fixed order of the groups, for the groups that have one.
     *
     * @param  Caller  $caller  Who searches.
     * @param  string  $words  The words typed, checked by the form request.
     * @param  ?list<SearchGroup>  $groups  Only these groups; null for every group.
     * @param  int  $resultLimit  The most lines of each group, from 1.
     * @return list<SearchGroupPage>|Refusal A refusal with code `unavailable` when search is not set up or the engine cannot answer.
     */
    public function groups(Caller $caller, string $words, ?array $groups, int $resultLimit): array|Refusal
    {
        $engine = $this->engine();
        if ($engine instanceof Refusal) {
            return $engine;
        }
        $asked = [];
        foreach ($this->sources->all() as $source) {
            if (($groups !== null && ! in_array($source->group(), $groups, true)) || ! TokenChoice::isGrantedInAreaOf($caller, ...$source->permissions())) {
                continue;
            }
            $ask = $source->getQuery($caller, $words, $resultLimit + self::LOOKAHEAD, 0);
            if ($ask !== null) {
                $asked[] = [$source, $ask];
            }
        }
        if ($asked === []) {
            return [];
        }
        $found = $engine->search(array_map(static fn (array $one): SearchQuery => $one[1], $asked));
        if ($found instanceof Refusal) {
            return $this->notWorking();
        }
        $answer = [];
        foreach ($asked as $place => [$source, $ask]) {
            $one = $found[$place];
            if ($one instanceof Refusal) {
                $this->log->warning('One group of a search could not be answered, and the others are', ['group' => $source->group()->value, 'code' => $one->code->value]);

                continue;
            }
            $page = $this->page($caller, $source, $words, $one, 0, $resultLimit);
            if ($page->lines !== []) {
                $answer[] = new SearchGroupPage($source->group(), $page);
            }
        }

        return $answer;
    }

    /**
     * One page of one group's lines, best first. The group is read whole to its deepest place and every
     * document found is checked; the lines are then paged by the shared pager, the cursor bound to the
     * group and the words.
     *
     * @param  Caller  $caller  Who searches.
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words typed, checked by the form request.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  int  $limit  The most lines, from 1.
     * @param  bool  $counted  Whether the page carries the group's total: the lines that passed the check, to
     *                         the deepest place, and more where the engine holds more beyond it.
     * @return SearchResultPage|Refusal A refusal with code `invalidArgument` for a cursor not given for this group
     *                                  and these words, `unavailable` when search is not set up or the engine
     *                                  cannot answer.
     */
    public function lines(Caller $caller, SearchGroup $group, string $words, ?string $cursor, int $limit, bool $counted = false): SearchResultPage|Refusal
    {
        $engine = $this->engine();
        if ($engine instanceof Refusal) {
            return $engine;
        }
        $source = $this->sources->source($group);
        // A personal token its person narrowed is asked only the groups of the areas it was given (API-18).
        if ($source === null || ! TokenChoice::isGrantedInAreaOf($caller, ...$source->permissions())) {
            return new SearchResultPage([], null, null, $counted ? 0 : null, $counted ? false : null);
        }
        $read = $this->whole($caller, $source, $words);
        if ($read instanceof Refusal) {
            return $read;
        }
        [$whole, $beyond] = $read;
        $sliced = $this->pager->slice(
            array_map(static fn (array $one): SearchResult => $one[0], $whole),
            new PageRequest($cursor, $limit, $counted),
            static fn (SearchResult $line): string => $line->id,
            $beyond,
            self::boundTo($group, $words),
        );
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new SearchResultPage($sliced->items, $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore);
    }

    /**
     * Every line of one group for the caller, to the group's deepest place, each with its place in the
     * engine's order: the group read in windows of the most one ask may give, at most three asks, until
     * the engine holds no more or the {@see DEEPEST}th document is read, and every document found checked
     * in one batched read through the group's own reader. A document found twice gives one line, at its
     * first place.
     *
     * @param  Caller  $caller  Who searches.
     * @param  SearchSource  $source  The group's source.
     * @param  string  $words  The words typed.
     * @return array{0: list<array{SearchResult, int}>, 1: bool}|Refusal The lines, and whether the engine holds
     *                                                                   more beyond the deepest place; a refusal
     *                                                                   with code `unavailable` when an ask
     *                                                                   cannot be answered.
     */
    private function whole(Caller $caller, SearchSource $source, string $words): array|Refusal
    {
        $hits = [];
        $beyond = false;
        $mostAsks = intdiv(self::DEEPEST + SearchQuery::MOST_LIMIT - 1, SearchQuery::MOST_LIMIT);
        for ($offset = 0, $asks = 0; $offset < self::DEEPEST && $asks < $mostAsks; $asks++) {
            $ask = $source->getQuery($caller, $words, min(SearchQuery::MOST_LIMIT, self::DEEPEST - $offset), $offset);
            if ($ask === null) {
                return [[], false];
            }
            $found = $this->engine->search([$ask]);
            $one = $found instanceof Refusal ? $found : $found[0];
            if ($one instanceof Refusal) {
                return $this->notWorking();
            }
            foreach ($one->hits as $hit) {
                $hits[$hit->id] ??= $hit;
            }
            if (! $one->more || $one->hits === []) {
                break;
            }
            $offset += count($one->hits);
            $beyond = $offset >= self::DEEPEST;
        }
        if ($hits === []) {
            return [[], false];
        }
        $places = array_flip(array_map(strval(...), array_keys($hits)));
        $checked = [];
        foreach ($source->listLines($caller, array_values($hits)) as $line) {
            $place = $places[$line->id] ?? null;
            if ($place !== null && ! isset($checked[$line->id])) {
                $checked[$line->id] = [$line, $place];
            }
        }
        $checked = array_values($checked);
        usort($checked, static fn (array $one, array $other): int => $one[1] <=> $other[1]);

        return [$checked, $beyond];
    }

    /**
     * What a group's cursor is bound to: the group and a digest of the words, so a cursor goes on only in
     * the group and with the words it was given for, and never holds the words themselves.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words searched.
     */
    private static function boundTo(SearchGroup $group, string $words): string
    {
        return 'search '.$group->value.' '.substr(hash('sha256', $words), 0, 32);
    }

    /**
     * The search engine, or why there is none to ask.
     *
     * @return SearchEngine|Refusal A refusal with code `unavailable` where search is not set up.
     */
    private function engine(): SearchEngine|Refusal
    {
        return $this->engine->isSetUp() ? $this->engine : NoSearchEngine::refusal();
    }

    /**
     * The refusal of a search the engine could not answer.
     */
    private function notWorking(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, self::NOT_WORKING, 'The search engine could not answer now; try again shortly.');
    }

    /**
     * A group's first page in the search across groups, from what its one ask found: the final check, then the cursor where a further line
     * passed it. Where the check leaves no more lines than the limit and the engine says it holds more,
     * the page reads on, a window of {@see READ_ON} at a time, to the {@see DEEPEST}th document, before
     * it answers that there is no more: so documents the check drops never hide a line behind them, and
     * the number of lines a page gives says nothing of how many were dropped.
     *
     * @param  Caller  $caller  Who searches.
     * @param  SearchSource  $source  The group's source.
     * @param  string  $words  The words typed.
     * @param  SearchFound  $found  What the engine found, from the place asked.
     * @param  int  $offset  The place in the engine's order the ask started from.
     * @param  int  $limit  The most lines.
     */
    private function page(Caller $caller, SearchSource $source, string $words, SearchFound $found, int $offset, int $limit): SearchResultPage
    {
        $given = [];
        $start = $offset;
        while (true) {
            $last = $given === [] ? -1 : $given[array_key_last($given)][1];
            foreach ($this->checked($caller, $source, $found, $start) as [$line, $place]) {
                // A line is only ever of a document found, once, in the order found.
                if (! isset($given[$line->id]) && $place > $last) {
                    $given[$line->id] = [$line, $place];
                    $last = $place;
                }
            }
            $next = $start + count($found->hits);
            if (count($given) > $limit || ! $found->more || $found->hits === [] || $next >= self::DEEPEST) {
                break;
            }
            $ask = $source->getQuery($caller, $words, min(self::READ_ON, self::DEEPEST - $next), $next);
            $more = $ask === null ? null : $this->engine->search([$ask]);
            $one = is_array($more) ? $more[0] : null;
            if (! $one instanceof SearchFound) {
                break;
            }
            $found = $one;
            $start = $next;
        }
        $lines = array_values($given);
        if (count($lines) <= $limit) {
            return new SearchResultPage(array_map(static fn (array $one): SearchResult => $one[0], $lines), null, null, null, null);
        }
        $lines = array_slice($lines, 0, $limit);
        $last = $lines[$limit - 1];
        // The group's own page goes on from here: the lines given are the first of the group read whole.
        $next = $last[1] + 1 < self::DEEPEST ? $this->pager->sliceCursorAfter($last[0]->id, $limit - 1, self::boundTo($source->group(), $words)) : null;

        return new SearchResultPage(array_map(static fn (array $one): SearchResult => $one[0], $lines), $next, null, null, null);
    }

    /**
     * The lines of what one ask found that pass the final check, each with its place in the engine's order.
     *
     * @param  Caller  $caller  Who searches.
     * @param  SearchSource  $source  The group's source.
     * @param  SearchFound  $found  What the engine found.
     * @param  int  $start  The place in the engine's order of its first document.
     * @return list<array{SearchResult, int}>
     */
    private function checked(Caller $caller, SearchSource $source, SearchFound $found, int $start): array
    {
        if ($found->hits === []) {
            return [];
        }
        $places = array_flip($found->ids());
        $checked = [];
        foreach ($source->listLines($caller, $found->hits) as $line) {
            $place = $places[$line->id] ?? null;
            if ($place !== null) {
                $checked[] = [$line, $start + $place];
            }
        }
        usort($checked, static fn (array $one, array $other): int => $one[1] <=> $other[1]);

        return $checked;
    }
}
