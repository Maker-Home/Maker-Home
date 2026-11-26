<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\MergedBound;
use App\Support\Api\MergedPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Tests\TestCase;

/**
 * A list merged from sources pages forward and back (docs/design.md API-5): each source in memory keeps to
 * the bound it is given, as a source of a person's activity does.
 */
final class MergedPagerTest extends TestCase
{
    public function test_two_sources_at_one_moment_go_back_as_they_went_forward(): void
    {
        $moment = new \DateTimeImmutable('2001-02-03 04:05:06.5+00:00');
        // Three of each source at one moment, and one each a second before and after it.
        $sources = [
            'first' => [self::item($moment->modify('+1 second'), 'f9'), self::item($moment, 'f3'), self::item($moment, 'f2'), self::item($moment, 'f1'), self::item($moment->modify('-1 second'), 'f0')],
            'second' => [self::item($moment->modify('+1 second'), 's9'), self::item($moment, 's3'), self::item($moment, 's2'), self::item($moment, 's1'), self::item($moment->modify('-1 second'), 's0')],
        ];
        $forward = [];
        $cursor = null;
        $previous = null;
        do {
            $page = $this->page($sources, $cursor);
            $this->assertSame($forward === [], $page->previousCursor === null, 'Only the first page has no page before it.');
            $forward[] = self::keys($page);
            $previous = $page->previousCursor;
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        $back = [];
        while ($previous !== null) {
            $page = $this->page($sources, $previous);
            $this->assertSame(10, $page->totalSize, 'The total is the same whichever way a page was reached.');
            $back[] = self::keys($page);
            $previous = $page->previousCursor;
        }

        $this->assertSame([['f9', 's9'], ['f3', 'f2'], ['f1', 's3'], ['s2', 's1'], ['f0', 's0']], $forward);
        $this->assertSame(array_reverse(array_slice($forward, 0, -1)), $back);
    }

    public function test_an_item_added_ahead_of_the_first_page_then_back_from_the_second_answers_the_first_page_full(): void
    {
        $moment = new \DateTimeImmutable('2001-02-03 04:05:06.5+00:00');
        $sources = ['first' => [self::item($moment, 'f4'), self::item($moment, 'f3')], 'second' => [self::item($moment->modify('-1 second'), 's2'), self::item($moment->modify('-2 seconds'), 's1')]];
        $first = $this->page($sources, null);
        $second = $this->page($sources, $first->nextCursor);
        $this->assertSame(['s2', 's1'], self::keys($second));
        $sources['second'][] = self::item($moment->modify('+1 second'), 's9');

        $back = $this->page($sources, $second->previousCursor);
        $this->assertSame(['f4', 'f3'], self::keys($back), 'The page before is the two just before the page it came from.');
        $this->assertIsString($back->previousCursor);
        $firstAgain = $this->page($sources, $back->previousCursor);

        $this->assertSame([['s9', 'f4'], null], [self::keys($firstAgain), $firstAgain->previousCursor], 'One item is before it, so the first page is answered whole.');
    }

    /**
     * One page of the merged list, two items, its total asked.
     *
     * @param  array<string, list<array{at: \DateTimeImmutable, key: string}>>  $sources  Each source's items, by its name.
     * @param  ?string  $cursor  The cursor sent.
     * @return Page<array{at: \DateTimeImmutable, key: string}>
     */
    private function page(array $sources, ?string $cursor): Page
    {
        $readers = [];
        foreach ($sources as $name => $items) {
            $readers[$name] = static function (MergedBound $bound, int $limit) use ($items): array {
                $kept = array_values(array_filter($items, static fn (array $item): bool => $bound->admits($item['at'], $item['key'])));
                usort($kept, static fn (array $one, array $other): int => $bound->compare($one['at'], $one['key'], $other['at'], $other['key']));

                return array_slice($kept, 0, $limit);
            };
        }
        $page = $this->app->make(MergedPager::class)->page(
            $readers,
            new PageRequest($cursor, 2, true),
            static fn (array $item): \DateTimeImmutable => $item['at'],
            static fn (array $item): string => $item['key'],
            array_sum(array_map(count(...), $sources)),
        );
        $this->assertNotInstanceOf(Refusal::class, $page);

        return $page;
    }

    /**
     * An item of a source.
     *
     * @param  \DateTimeImmutable  $at  Its moment.
     * @param  string  $key  Its key.
     * @return array{at: \DateTimeImmutable, key: string}
     */
    private static function item(\DateTimeImmutable $at, string $key): array
    {
        return ['at' => $at, 'key' => $key];
    }

    /**
     * The keys of a page's items.
     *
     * @param  Page<array{at: \DateTimeImmutable, key: string}>  $page  The page.
     * @return list<string>
     */
    private static function keys(Page $page): array
    {
        return array_column($page->items, 'key');
    }
}
