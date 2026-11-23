<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers of setting an instructor's figure and of adding a note to a
 * queue's item (docs/design.md INS-6, QUE-2): the kept answers of correctInstructorEarning and
 * addQueueItemNote, whose answers gained a field, are removed, and every other operation's are kept.
 */
final class InstructorPayKeptAnswersMigrationTest extends TestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_574101_forget_the_kept_answers_of_a_correction_and_a_queue_note.php';

    public function test_the_kept_answers_of_a_correction_and_a_note_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['correctInstructorEarning', 'addQueueItemNote', 'recordInstructorPayment', 'createBroadcast'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['createBroadcast', 'recordInstructorPayment'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
