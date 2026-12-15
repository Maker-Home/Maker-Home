<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Support\Search\SearchSources;
use PHPUnit\Framework\TestCase;
use Tests\Support\Search\SampleSearchSource;

/**
 * The registry of what can be searched (docs/design.md ADM-13): one source for each group, made the first
 * time it is asked for and once, listed in the fixed order of the groups whatever order the parts added
 * them in; a group added twice, and a source that answers another group than the one it was added under,
 * are refused.
 */
final class SearchSourcesTest extends TestCase
{
    public function test_sources_are_listed_in_the_fixed_order_of_the_groups_and_each_is_made_once(): void
    {
        $sources = new SearchSources;
        $made = 0;
        $sources->add(SearchGroup::Plugins, static function () use (&$made): SearchSource {
            $made++;

            return new SampleSearchSource(SearchGroup::Plugins);
        });
        $sources->add(SearchGroup::People, static fn (): SearchSource => new SampleSearchSource(SearchGroup::People));

        $this->assertSame(0, $made, 'Nothing is made as it is added.');
        $this->assertSame([SearchGroup::People, SearchGroup::Plugins], $sources->groups());
        $this->assertSame([SearchGroup::People, SearchGroup::Plugins], array_map(static fn (SearchSource $source): SearchGroup => $source->group(), $sources->all()));
        $this->assertSame($sources->source(SearchGroup::Plugins), $sources->source(SearchGroup::Plugins));
        $this->assertSame(1, $made, 'A source is made once.');
        $this->assertNull($sources->source(SearchGroup::Sessions));
        $this->assertFalse($sources->has(SearchGroup::Sessions));
        $this->assertSame([], $sources->watching('person'), 'A type no source watches is watched by none.');
    }

    public function test_the_groups_are_in_the_fixed_order_a_result_lists_them(): void
    {
        $this->assertSame(
            ['people', 'sessions', 'programs', 'certifications', 'invoices', 'payments', 'documents', 'plans', 'roles', 'clients', 'plugins'],
            array_map(static fn (SearchGroup $group): string => $group->value, SearchGroup::cases()),
        );
    }

    public function test_a_group_added_twice_is_refused(): void
    {
        $sources = new SearchSources;
        $sources->add(SearchGroup::Roles, static fn (): SearchSource => new SampleSearchSource(SearchGroup::Roles));

        $this->expectException(\LogicException::class);
        $sources->add(SearchGroup::Roles, static fn (): SearchSource => new SampleSearchSource(SearchGroup::Roles));
    }

    public function test_a_source_that_answers_another_group_is_refused(): void
    {
        $sources = new SearchSources;
        $sources->add(SearchGroup::Roles, static fn (): SearchSource => new SampleSearchSource(SearchGroup::Plans));

        $this->expectException(\LogicException::class);
        $sources->source(SearchGroup::Roles);
    }
}
