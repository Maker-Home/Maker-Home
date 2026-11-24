<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\Search\SearchEngine;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\SearchGroup;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use App\Support\Search\SearchAsk;
use App\Support\Search\SearchCursors;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchGroupPage;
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
 * It answers no count. A group asks the engine for its page and {@see LOOKAHEAD} more, and gives a cursor
 * only where one of those further documents passed the same check, so a cursor always leads to a line.
 * Where the check leaves a page short and the engine holds more, the page reads on before it says there
 * is no more. No search reaches past the {@see DEEPEST}th document of the engine's order. Every group's first page is one
 * call to the engine, held to the search's own limit, and one batched read for each group that found
 * something: those are its largest cost.
 *
 * Where search is not set up, or with the engine down, both answer `unavailable` in a plain sentence,
 * and nothing else notices.
 */
final readonly class SearchAnswers
{
    /** How many documents beyond a page are asked for, to tell whether a further line exists. */
    public const int LOOKAHEAD = 3;

    /** The deepest place in the engine's order a search reaches: no line is given past it. */
    public const int DEEPEST = SearchAsk::MOST_OFFSET;

    /** How many documents each further window asks for where a page reads on past documents the check dropped. */
    public const int READ_ON = 50;

    /** What a person reads while the engine cannot answer. */
    public const string NOT_WORKING = 'Search is not working right now. Every list still has its own filter.';

    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchEngine  $engine  The search engine.
     * @param  SearchCursors  $cursors  Seals and opens the cursors of lines.
     * @param  LoggerInterface  $log  Where an ask that failed alone is noted.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchEngine $engine,
        private SearchCursors $cursors,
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
            if (($groups !== null && ! in_array($source->group(), $groups, true)) || ! TokenChoice::givesAreaOf($caller, ...$source->permissions())) {
                continue;
            }
            $ask = $source->ask($caller, $words, $resultLimit + self::LOOKAHEAD, 0);
            if ($ask !== null) {
                $asked[] = [$source, $ask];
            }
        }
        if ($asked === []) {
            return [];
        }
        $found = $engine->find(array_map(static fn (array $one): SearchAsk => $one[1], $asked));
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
     * One page of one group's lines, best first.
     *
     * @param  Caller  $caller  Who searches.
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words typed, checked by the form request.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  int  $limit  The most lines, from 1.
     * @return SearchResultPage|Refusal A refusal with code `malformed` for a cursor not given for this group
     *                                  and these words, `unavailable` when search is not set up or the engine
     *                                  cannot answer.
     */
    public function lines(Caller $caller, SearchGroup $group, string $words, ?string $cursor, int $limit): SearchResultPage|Refusal
    {
        $offset = 0;
        if ($cursor !== null) {
            $opened = $this->cursors->open($cursor, $group, $words);
            if ($opened === null || $opened >= self::DEEPEST) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this search gave out for these words.']);
            }
            $offset = $opened;
        }
        $engine = $this->engine();
        if ($engine instanceof Refusal) {
            return $engine;
        }
        $source = $this->sources->source($group);
        // A personal token its person narrowed is asked only the groups of the areas it was given (API-18).
        if ($source !== null && ! TokenChoice::givesAreaOf($caller, ...$source->permissions())) {
            return new SearchResultPage([], null);
        }
        $ask = $source?->ask($caller, $words, min($limit + self::LOOKAHEAD, self::DEEPEST - $offset), $offset);
        if ($source === null || $ask === null) {
            return new SearchResultPage([], null);
        }
        $found = $engine->find([$ask]);
        $one = $found instanceof Refusal ? $found : $found[0];
        if ($one instanceof Refusal) {
            return $this->notWorking();
        }

        return $this->page($caller, $source, $words, $one, $offset, $limit);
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
     * A page of lines from what one ask found: the final check, then the cursor where a further line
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
            $ask = $source->ask($caller, $words, min(self::READ_ON, self::DEEPEST - $next), $next);
            $more = $ask === null ? null : $this->engine->find([$ask]);
            $one = is_array($more) ? $more[0] : null;
            if (! $one instanceof SearchFound) {
                break;
            }
            $found = $one;
            $start = $next;
        }
        $lines = array_values($given);
        if (count($lines) <= $limit) {
            return new SearchResultPage(array_map(static fn (array $one): SearchResult => $one[0], $lines), null);
        }
        $lines = array_slice($lines, 0, $limit);
        $next = $lines[$limit - 1][1] + 1;

        return new SearchResultPage(array_map(static fn (array $one): SearchResult => $one[0], $lines), $next < self::DEEPEST ? $this->cursors->seal($source->group(), $words, $next) : null);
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
        foreach ($source->lines($caller, $found->hits) as $line) {
            $place = $places[$line->id] ?? null;
            if ($place !== null) {
                $checked[] = [$line, $start + $place];
            }
        }
        usort($checked, static fn (array $one, array $other): int => $one[1] <=> $other[1]);

        return $checked;
    }
}
