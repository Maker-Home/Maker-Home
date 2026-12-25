<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\TableCells;
use PHPUnit\Framework\TestCase;

/**
 * A table's cells are each given their column's heading, a cell that says its own keeps it, a wide cell moves the
 * columns on, the actions column is marked with no heading, and what was escaped stays escaped.
 */
final class TableCellsTest extends TestCase
{
    public function test_each_cell_is_given_its_columns_heading(): void
    {
        $rows = TableCells::labelled('<tr><td>Sample Person</td><td>First plan</td></tr><tr><td>Another</td><td>Second plan</td></tr>', ['Name', 'Plan']);

        $this->assertSame('<tr><td data-label="Name">Sample Person</td><td data-label="Plan">First plan</td></tr><tr><td data-label="Name">Another</td><td data-label="Plan">Second plan</td></tr>', $rows);
    }

    public function test_a_cell_that_says_its_heading_keeps_it_and_a_wide_cell_moves_the_columns_on(): void
    {
        $rows = TableCells::labelled('<tr><th scope="row" data-label="Own">A</th><td colspan="2">B</td><td>C</td></tr>', ['Name', 'Plan', 'Status', 'Paid through']);

        $this->assertSame('<tr><th scope="row" data-label="Own">A</th><td colspan="2" data-label="Plan">B</td><td data-label="Paid through">C</td></tr>', $rows);
    }

    public function test_the_actions_column_is_marked_and_given_no_heading(): void
    {
        $rows = TableCells::labelled('<tr><td>A</td><td><a href="/x">Open</a></td></tr>', ['Name', 'What can be done'], true);

        $this->assertSame('<tr><td data-label="Name">A</td><td data-actions=""><a href="/x">Open</a></td></tr>', $rows);
    }

    public function test_what_was_escaped_stays_escaped(): void
    {
        $rows = TableCells::labelled('<tr><td title="a &quot;b&quot;">&lt;script&gt;x&lt;/script&gt; &amp; y</td></tr>', ['Name <b>']);

        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt; &amp; y', $rows);
        $this->assertStringContainsString('data-label="Name <b>"', $rows);
        $this->assertStringContainsString('title="a &quot;b&quot;"', $rows);
        $this->assertStringNotContainsString('<script>', $rows);
    }

    public function test_no_rows_are_none(): void
    {
        $this->assertSame('', TableCells::labelled("  \n ", ['Name']));
    }
}
