<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\SearchGroup;
use App\Services\Integrations\GuardedSearchPlugin;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Search\SearchCursors;
use App\Support\Search\SearchGroupPage;
use App\Support\Search\SearchLinePage;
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
 * only where one of those further documents passed the same check, so a cursor always leads to a line. No
 * search reaches past the {@see DEEPEST}th document of the engine's order. Every group's first page is one
 * call to the engine, held to the search's own limit, and one batched read for each group that found
 * something: those are its largest cost.
 *
 * With no search plugin in use, or with the engine down, both answer `unavailable` in a plain sentence,
 * and nothing else notices.
 */
final readonly class SearchAnswers
{
    /** How many documents beyond a page are asked for, to tell whether a further line exists. */
    public const int LOOKAHEAD = 3;

    /** The deepest place in the engine's order a search reaches: no line is given past it. */
    public const int DEEPEST = SearchAsk::MOST_OFFSET;

    /** What a person reads while the engine cannot answer. */
    public const string NOT_WORKING = 'Search is not working right now. Every list still has its own filter.';

    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchPlugins  $plugins  The search plugin used.
     * @param  SearchCursors  $cursors  Seals and opens the cursors of lines.
     * @param  LoggerInterface  $log  Where an ask that failed alone is noted.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchPlugins $plugins,
        private SearchCursors $cursors,
        private LoggerInterface $log,
    ) {}

    /**
     * Every group's first page of lines, in the fixed order of the groups, for the groups that have one.
     *
     * @param  Caller  $caller  Who searches.
     * @param  string  $words  The words typed, checked by the form request.
     * @param  ?list<SearchGroup>  $groups  Only these groups; null for every group.
     * @param  int  $lineLimit  The most lines of each group, from 1.
     * @return list<SearchGroupPage>|Refusal A refusal with code `unavailable` when no search plugin is in use or the engine cannot answer.
     */
    public function groups(Caller $caller, string $words, ?array $groups, int $lineLimit): array|Refusal
    {
        $plugin = $this->plugin();
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $asked = [];
        foreach ($this->sources->all() as $source) {
            if ($groups !== null && ! in_array($source->group(), $groups, true)) {
                continue;
            }
            $ask = $source->ask($caller, $words, $lineLimit + self::LOOKAHEAD, 0);
            if ($ask !== null) {
                $asked[] = [$source, $ask];
            }
        }
        if ($asked === []) {
            return [];
        }
        $found = $plugin->find(array_map(static fn (array $one): SearchAsk => $one[1], $asked));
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
            $page = $this->page($caller, $source, $words, $one, 0, $lineLimit);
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
     * @return SearchLinePage|Refusal A refusal with code `malformed` for a cursor not given for this group
     *                                and these words, `unavailable` when no search plugin is in use or the
     *                                engine cannot answer.
     */
    public function lines(Caller $caller, SearchGroup $group, string $words, ?string $cursor, int $limit): SearchLinePage|Refusal
    {
        $offset = 0;
        if ($cursor !== null) {
            $opened = $this->cursors->open($cursor, $group, $words);
            if ($opened === null || $opened >= self::DEEPEST) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this search gave out for these words.']);
            }
            $offset = $opened;
        }
        $plugin = $this->plugin();
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $source = $this->sources->source($group);
        $ask = $source?->ask($caller, $words, min($limit + self::LOOKAHEAD, self::DEEPEST - $offset), $offset);
        if ($source === null || $ask === null) {
            return new SearchLinePage([], null);
        }
        $found = $plugin->find([$ask]);
        $one = $found instanceof Refusal ? $found : $found[0];
        if ($one instanceof Refusal) {
            return $this->notWorking();
        }

        return $this->page($caller, $source, $words, $one, $offset, $limit);
    }

    /**
     * The search plugin, or why there is none to ask.
     *
     * @return GuardedSearchPlugin|Refusal A refusal with code `unavailable`.
     */
    private function plugin(): GuardedSearchPlugin|Refusal
    {
        if ($this->plugins->used() === null) {
            return new Refusal(RefusalCode::Unavailable, 'Search is not set up yet.', 'No search plugin is in use.');
        }
        $plugin = $this->plugins->plugin();

        return $plugin instanceof Refusal ? $this->notWorking() : $plugin;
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
     * passed it.
     *
     * @param  Caller  $caller  Who searches.
     * @param  SearchSource  $source  The group's source.
     * @param  string  $words  The words typed.
     * @param  SearchFound  $found  What the engine found, from the place asked.
     * @param  int  $offset  The place in the engine's order the ask started from.
     * @param  int  $limit  The most lines.
     */
    private function page(Caller $caller, SearchSource $source, string $words, SearchFound $found, int $offset, int $limit): SearchLinePage
    {
        if ($found->hits === []) {
            return new SearchLinePage([], null);
        }
        $places = array_flip($found->ids());
        $given = [];
        foreach ($source->lines($caller, $found->hits) as $line) {
            // A line is only ever of a document found, once, in the order found.
            $place = $places[$line->id] ?? null;
            if ($place === null || isset($given[$line->id]) || ($given !== [] && $place <= $places[array_key_last($given)])) {
                continue;
            }
            $given[$line->id] = $line;
        }
        $lines = array_values($given);
        if (count($lines) <= $limit) {
            return new SearchLinePage($lines, null);
        }
        $lines = array_slice($lines, 0, $limit);
        $next = $offset + $places[$lines[$limit - 1]->id] + 1;

        return new SearchLinePage($lines, $next < self::DEEPEST ? $this->cursors->seal($source->group(), $words, $next) : null);
    }
}
