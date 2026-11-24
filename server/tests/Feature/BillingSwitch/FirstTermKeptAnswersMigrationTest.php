<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers of switching a membership's biller and of adding a note to
 * a queue's item (docs/design.md MIG-17, MIG-42): a row gained what a switch would lead to and an item
 * whose records it is judged by, so those kept answers are removed, and every other operation's are kept.
 */
final class FirstTermKeptAnswersMigrationTest extends TestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_700101_forget_the_kept_answers_of_a_biller_switch_before_its_first_term.php';

    public function test_the_kept_answers_of_a_switch_and_a_note_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['addQueueItemNote', 'switchMembershipBiller', 'takeQueueItem'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['takeQueueItem'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
