<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Enums\Catalogue\RefusalCode;
use App\Services\Database\MigrationCatalogue;
use App\Support\Refusal;
use Tests\TestCase;

/**
 * The catalogue of migrations finds a migration by its whole name or by words, and refuses a folder that is
 * not one.
 */
final class MigrationCatalogueTest extends TestCase
{
    private const array AMONG = ['0001_01_01_000000_create_framework_tables', '0001_01_01_000001_create_migration_steps_table', '0002_01_01_000001_create_framework_notes'];

    public function test_a_name_given_whole_is_the_one_meant_even_where_others_contain_it(): void
    {
        $catalogue = $this->app->make(MigrationCatalogue::class);

        $this->assertSame(['0001_01_01_000000_create_framework_tables'], $catalogue->matching('0001_01_01_000000_create_framework_tables', self::AMONG));
    }

    public function test_words_pick_out_every_name_that_contains_them_and_nothing_picks_out_none(): void
    {
        $catalogue = $this->app->make(MigrationCatalogue::class);

        $this->assertSame([self::AMONG[0], self::AMONG[2]], $catalogue->matching('framework', self::AMONG));
        $this->assertSame([], $catalogue->matching('nothing_is_called_this', self::AMONG));
        $this->assertSame([], $catalogue->matching('', self::AMONG));
    }

    public function test_a_folder_that_is_not_an_absolute_path_to_a_folder_is_refused_and_none_is_added(): void
    {
        $catalogue = $this->app->make(MigrationCatalogue::class);
        $before = $catalogue->files();

        $result = $catalogue->addFolders([sys_get_temp_dir(), 'relative/folder']);

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::InvalidArgument, $result->code);
        $this->assertStringContainsString("'relative/folder' is not one", $result->message);
        $this->assertSame($before, $catalogue->files());
        $this->assertTrue($catalogue->addFolders([sys_get_temp_dir()]));
    }
}
