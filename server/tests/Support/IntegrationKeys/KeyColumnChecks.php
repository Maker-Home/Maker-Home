<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/**
 * That a table's check holds a pair of actor columns to one actor (docs/design.md API-22): a row that names
 * a key as who did an act is refused a person beside it, written past the audit path in a migration's
 * window and taken back after.
 */
final class KeyColumnChecks
{
    /**
     * Try to name a person beside the key on a row, and see the check refuse it.
     *
     * @param  TestCase  $test  The test asking.
     * @param  Application  $app  The application.
     * @param  string  $table  The table.
     * @param  int  $rowKey  The row, which names a key.
     * @param  string  $verb  The act, as the columns name it.
     * @param  int  $personKey  A person on file.
     */
    public static function assertHeld(TestCase $test, Application $app, string $table, int $rowKey, string $verb, int $personKey): void
    {
        DB::beginTransaction();
        try {
            $app->make(MigrationWindow::class)->during(static function () use ($table, $rowKey, $verb, $personKey): void {
                DB::table($table)->where('id', $rowKey)->update(["{$verb}_by_person_id" => $personKey]);
            });
            $test->fail("The check of {$table} refuses a person beside the key.");
        } catch (QueryException $refused) {
            $test->assertStringContainsString("{$table}_one_{$verb}_by", $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }
}
