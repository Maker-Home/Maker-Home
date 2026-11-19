<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers that do not say whether an item is renewable (docs/design.md
 * SVC-4, SVC-11): the kept answers of takeItem, assignItem and confirmUnitEmpty, whose recurring item gained
 * `renewable` and `yours.renewal`, are removed, and every other operation's are kept.
 */
final class RenewableKeptAnswersMigrationTest extends TestCase
{
    /** The migration, by its path. */
    private const string MIGRATION = 'database/migrations/2026_11_19_657101_forget_the_kept_answers_that_say_whether_an_item_is_renewable.php';

    public function test_the_kept_answers_of_the_shape_of_before_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['takeItem', 'assignItem', 'confirmUnitEmpty', 'buyItem', 'renewRecurringItem'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 202, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['buyItem', 'renewRecurringItem'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
