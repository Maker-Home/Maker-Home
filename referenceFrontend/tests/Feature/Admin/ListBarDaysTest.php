<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use Illuminate\Support\Facades\Blade;

/**
 * A range of days on the list's bar (docs/design.md ADM-1), for any list: one that ends before its
 * second day reads "Before", and one through its last day reads "Until", in its field and in its pill.
 */
final class ListBarDaysTest extends AdminTestCase
{
    public function test_a_range_through_its_last_day_reads_until_and_one_that_ends_before_it_reads_before(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $list = new ListDeclaration('admin.people.index', 'listPeople', filters: [
            ListFilter::days('meetsFrom', 'meetsUntil', 'Meets')->throughLastDay()->shownFromStart(),
            ListFilter::days('createdFrom', 'createdBefore', 'Created')->shownFromStart(),
        ]);

        $bar = app(ListBars::class)->bar($list, ListReader::read($list, ['meetsFrom' => '2026-01-03', 'meetsUntil' => '2026-01-09', 'createdBefore' => '2026-01-09']));
        $html = Blade::render('<x-list-bar :bar="$bar" label="Things" />', ['bar' => $bar]);

        $this->assertStringContainsString('>Meets: from 3 Jan 2026, until 9 Jan 2026<', $html);
        $this->assertMatchesRegularExpression('#<label class="form-label" for="bar-meetsUntil">Until</label>#', $html);
        $this->assertStringContainsString('>Created: before 9 Jan 2026<', $html);
        $this->assertMatchesRegularExpression('#<label class="form-label" for="bar-createdBefore">Before</label>#', $html);
    }
}
