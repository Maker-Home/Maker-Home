<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Support\Api\CursorPager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Where one row stands in a real query (docs/design.md ADM-1, R526, SEC-48): the rows on either side
 * under the query's own order, its place and the total, counted to the limit and no further, and the walk
 * of a list kept to a fact the database cannot count. The lists are rows the database makes up, so no
 * other test's rows reach them.
 */
final class CursorPagerNeighborsTest extends TestCase
{
    public function test_each_row_has_the_rows_beside_it_under_an_order_of_two_columns_running_two_ways_with_equal_values(): void
    {
        $order = [4, 2, 1, 6, 3, 5];

        foreach ($order as $place => $id) {
            $placed = $this->pager()->neighbors($this->letters(), (object) ['id' => $id, 'letter' => $this->letterOf($id)]);

            $this->assertSame($order[$place - 1] ?? null, $this->idOf($placed->previous), "The row before {$id}.");
            $this->assertSame($order[$place + 1] ?? null, $this->idOf($placed->next), "The row after {$id}.");
            $this->assertSame([$place + 1, 6, false, true], [$placed->place, $placed->total, $placed->totalIsMore, $placed->inList]);
        }
    }

    public function test_a_row_the_filter_no_longer_keeps_is_placed_by_its_own_values_and_is_not_in_the_list(): void
    {
        $placed = $this->pager()->neighbors($this->letters()->where('id', '<>', 2), (object) ['id' => 2, 'letter' => 'a']);

        $this->assertSame([4, 1], [$this->idOf($placed->previous), $this->idOf($placed->next)]);
        $this->assertSame([null, 5, false], [$placed->place, $placed->total, $placed->inList]);
    }

    public function test_the_counts_stop_past_their_limit_and_a_row_past_it_has_no_place(): void
    {
        $count = CursorPager::COUNT_LIMIT + 5;
        $series = fn (): Builder => DB::query()->fromRaw("generate_series(1, {$count}) as listed(id)")->orderBy('id');

        $near = $this->pager()->neighbors($series(), (object) ['id' => 7]);
        $far = $this->pager()->neighbors($series(), (object) ['id' => CursorPager::COUNT_LIMIT + 3]);

        $this->assertSame([7, CursorPager::COUNT_LIMIT, true], [$near->place, $near->total, $near->totalIsMore]);
        $this->assertSame([6, 8], [$this->idOf($near->previous), $this->idOf($near->next)]);
        $this->assertNull($far->place, 'A row past the limit has no place.');
        $this->assertSame([CursorPager::COUNT_LIMIT + 2, CursorPager::COUNT_LIMIT + 4], [$this->idOf($far->previous), $this->idOf($far->next)]);
    }

    public function test_the_first_row_has_none_before_and_the_last_none_after(): void
    {
        $first = $this->pager()->neighbors($this->letters(), (object) ['id' => 4, 'letter' => 'a']);
        $last = $this->pager()->neighbors($this->letters(), (object) ['id' => 5, 'letter' => 'c']);

        $this->assertSame([null, 2], [$this->idOf($first->previous), $this->idOf($first->next)]);
        $this->assertSame([3, null], [$this->idOf($last->previous), $this->idOf($last->next)]);
    }

    public function test_a_list_kept_to_a_derived_fact_is_walked_each_way_and_answers_no_place(): void
    {
        $series = fn (): Builder => DB::query()->fromRaw('generate_series(1, 500) as listed(id)')->orderBy('id');
        $everyHundredth = static fn (array $rows): array => array_values(array_filter($rows, static fn (\stdClass $row): bool => ((int) ($row->id ?? 0)) % 100 === 0));

        $kept = $this->pager()->neighborsKeptTo($series(), (object) ['id' => 200], $everyHundredth, 1000);
        $left = $this->pager()->neighborsKeptTo($series(), (object) ['id' => 250], $everyHundredth, 1000);
        $short = $this->pager()->neighborsKeptTo($series(), (object) ['id' => 250], $everyHundredth, 30);

        $this->assertSame([100, 300, null, null, true], [$this->idOf($kept->previous), $this->idOf($kept->next), $kept->place, $kept->total, $kept->inList]);
        $this->assertSame([200, 300, false], [$this->idOf($left->previous), $this->idOf($left->next), $left->inList]);
        $this->assertSame([null, null], [$this->idOf($short->previous), $this->idOf($short->next)], 'The walk reads no more than its limit each way.');
    }

    public function test_a_list_ordered_by_an_expression_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        $this->pager()->neighbors($this->letters()->reorder()->orderByRaw('id * 2'), (object) ['id' => 1]);
    }

    /**
     * Six rows by letter from first to last, and by id from last to first within a letter: 4, 2, 1, 6, 3, 5.
     */
    private function letters(): Builder
    {
        return DB::query()
            ->fromRaw("(values (1, 'a'), (2, 'a'), (3, 'b'), (4, 'a'), (5, 'c'), (6, 'b')) as listed(id, letter)")
            ->orderBy('letter')->orderByDesc('id');
    }

    /**
     * The letter of a row of {@see letters()}.
     *
     * @param  int  $id  The row's id.
     */
    private function letterOf(int $id): string
    {
        return [1 => 'a', 2 => 'a', 3 => 'b', 4 => 'a', 5 => 'c', 6 => 'b'][$id];
    }

    /**
     * The id of a neighbor as the query read it, or null for none.
     *
     * @param  ?object  $row  The neighbor.
     */
    private function idOf(?object $row): ?int
    {
        return is_object($row) && isset($row->id) && is_numeric($row->id) ? (int) $row->id : null;
    }

    /**
     * The pager.
     */
    private function pager(): CursorPager
    {
        return $this->app->make(CursorPager::class);
    }
}
