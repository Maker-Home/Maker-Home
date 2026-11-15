<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Services\Search\SearchGroupPathResolver;
use App\Support\Search\SearchCursors;
use Tests\TestCase;

/**
 * The cursors of a search's lines (docs/design.md ADM-13, API-5): sealed, opened only for the group and
 * the words they were given for, holding no word, and refused when changed; and the group a path names.
 */
final class SearchCursorsTest extends TestCase
{
    public function test_a_cursor_opens_to_its_place_for_its_own_group_and_words_alone(): void
    {
        $cursors = $this->app->make(SearchCursors::class);

        $sealed = $cursors->seal(SearchGroup::Events, 'band saw', 53);

        $this->assertSame(53, $cursors->open($sealed, SearchGroup::Events, 'band saw'));
        $this->assertNull($cursors->open($sealed, SearchGroup::People, 'band saw'), 'Another group.');
        $this->assertNull($cursors->open($sealed, SearchGroup::Events, 'band saws'), 'Other words.');
        $this->assertStringNotContainsStringIgnoringCase('band', (string) base64_decode(strtr($sealed, '-_', '+/'), true));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $sealed);
    }

    public function test_a_changed_or_foreign_cursor_opens_to_nothing(): void
    {
        $cursors = $this->app->make(SearchCursors::class);
        $sealed = $cursors->seal(SearchGroup::Events, 'lathe', 5);
        $changed = substr($sealed, 0, -2).(str_ends_with($sealed, 'AA') ? 'BB' : 'AA');

        $this->assertNull($cursors->open($changed, SearchGroup::Events, 'lathe'));
        $this->assertNull($cursors->open('not a cursor', SearchGroup::Events, 'lathe'));
        $this->assertNull($cursors->open(rtrim(strtr(base64_encode('{"g":"events","o":5}'), '+/', '-_'), '='), SearchGroup::Events, 'lathe'));
    }

    public function test_a_path_names_a_group_by_its_key_and_nothing_else(): void
    {
        $resolver = new SearchGroupPathResolver;

        $this->assertSame(SearchGroup::IntegrationKeys, $resolver->resolve('integrationKeys', []));
        $this->assertNull($resolver->resolve('IntegrationKeys', []));
        $this->assertNull($resolver->resolve('nothing', []));
    }
}
