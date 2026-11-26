<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Services\Search\SearchGroupPathResolver;
use Tests\TestCase;

/**
 * The group a search's path names (docs/design.md ADM-13).
 */
final class SearchGroupPathResolverTest extends TestCase
{
    public function test_a_path_names_a_group_by_its_key_and_nothing_else(): void
    {
        $resolver = new SearchGroupPathResolver;

        $this->assertSame(SearchGroup::Clients, $resolver->resolve('clients', []));
        $this->assertNull($resolver->resolve('Clients', []));
        $this->assertNull($resolver->resolve('nothing', []));
    }
}
