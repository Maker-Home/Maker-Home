<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Services\Search\SearchCopy;
use App\Services\Search\SearchResources;
use App\Support\Search\SearchDocument;

/**
 * One group's pages of lines (docs/design.md ADM-13, API-5), through the whole API layer: the group is
 * read whole to its deepest place and every document found is checked against its record before the page
 * is cut, so every page but the last is full, the lines are exactly those that pass in the engine's order,
 * a document whose record the caller may not be given is on no page, every page's total is the count of
 * the lines the caller is given, and a page asks the engine at most three times.
 */
final class SearchResultPagesTest extends SearchTestCase
{
    public function test_a_group_whose_first_hits_fail_the_check_gives_full_pages_of_exactly_the_lines_that_pass_in_the_engine_s_order(): void
    {
        [$memberPerson, $member] = $this->signedIn();
        [$otherPerson] = $this->signedIn();
        $shown = [];
        foreach (range(1, 40) as $n) {
            $id = sprintf('evtLathe%03d', $n);
            if ($n % 7 === 3) {
                // Changed since the copy was made: a draft now.
                $this->sessionsSource->write($id, 'Lathe night', published: false);
            } elseif ($n > 8 && $n % 5 === 2) {
                $this->sessionsSource->write($id, 'Lathe night', audience: [$memberPerson->public_id]);
                $shown[] = $id;
            } elseif ($n <= 8 || $n % 4 === 0) {
                // For another person alone: the caller is cut from it.
                $this->sessionsSource->write($id, 'Lathe night', audience: [$otherPerson->public_id]);
            } else {
                $this->sessionsSource->write($id, 'Lathe night');
                $shown[] = $id;
            }
        }
        $this->rebuilt();
        foreach (range(1, 40) as $n) {
            // The engine's copy says everyone may see each, as a copy made before its record changed would.
            $this->engine->plant('testSessions', new SearchDocument(sprintf('evtLathe%03d', $n), ['title' => 'Lathe night', 'published' => true, 'private' => false, 'endsAt' => now()->getTimestamp() + 3600, 'audience' => ['everyone']]));
        }
        // Deleted since the copy was made: the engine still holds it, and no record does.
        $this->engine->plant('testSessions', new SearchDocument('evtLathe000', ['title' => 'Lathe night', 'published' => true, 'private' => false, 'endsAt' => now()->getTimestamp() + 3600, 'audience' => ['everyone']]));

        $seen = [];
        $sizes = [];
        $totals = [];
        $cursor = null;
        do {
            $page = $this->lines(SearchGroup::Sessions, 'lathe', $member, ['limit' => 4, 'returnTotalSize' => 'true', ...($cursor === null ? [] : ['cursor' => $cursor])])->assertStatus(200);
            $ids = array_column((array) $page->json('items'), 'id');
            $seen = [...$seen, ...$ids];
            $sizes[] = count($ids);
            $totals[] = [$page->json('totalSize'), $page->json('totalSizeIsMore')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor) && count($sizes) < 20);

        $this->assertSame('evtLathe009', $shown[0], 'The first nine hits fail the check.');
        $this->assertSame($shown, $seen, 'Exactly the lines that pass, in the engine\'s order, each once.');
        $this->assertSame(array_fill(0, count($sizes) - 1, 4), array_slice($sizes, 0, -1), 'Every page but the last is full.');
        $this->assertGreaterThan(0, end($sizes));
        $this->assertSame(array_fill(0, count($sizes), [count($shown), false]), $totals, 'Every page says the total of the lines the caller is given, which is the lines walked.');
    }

    public function test_a_page_asks_the_engine_at_most_three_times_and_a_group_deeper_than_250_gives_250_and_no_cursor_past_it(): void
    {
        [, $member] = $this->signedIn();
        foreach (range(1, 260) as $n) {
            $this->sessionsSource->write(sprintf('evtDrill%03d', $n), "Drill press {$n}");
        }
        foreach (range(1, 3) as $n) {
            $this->sessionsSource->write("evtMill{$n}", "Mill night {$n}");
        }
        $this->rebuilt();

        $calls = $this->engine->calls;
        $few = $this->lines(SearchGroup::Sessions, 'mill', $member)->assertStatus(200);
        $this->assertSame(1, $this->engine->calls - $calls, 'A group the first ask reads whole asks once.');
        $this->assertCount(3, (array) $few->json('items'));
        $this->assertNull($few->json('nextCursor'));

        $seen = [];
        $sizes = [];
        $cursor = null;
        do {
            $calls = $this->engine->calls;
            $page = $this->lines(SearchGroup::Sessions, 'drill', $member, ['limit' => 40, ...($cursor === null ? [] : ['cursor' => $cursor])])->assertStatus(200);
            $this->assertSame(3, $this->engine->calls - $calls, 'A group deeper than its deepest place is read in three asks.');
            $ids = array_column((array) $page->json('items'), 'id');
            $seen = [...$seen, ...$ids];
            $sizes[] = count($ids);
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor) && count($sizes) < 10);

        $this->assertSame([40, 40, 40, 40, 40, 40, 10], $sizes);
        $this->assertSame(array_map(static fn (int $n): string => sprintf('evtDrill%03d', $n), range(1, SearchResources::DEEPEST)), $seen, 'The best 250, in order, and no cursor past them.');
    }

    /**
     * Write the copy from the sources, as a rebuild does.
     */
    private function rebuilt(): void
    {
        $outcomes = $this->app->make(SearchCopy::class)->rebuild();
        $this->assertIsArray($outcomes);
    }
}
