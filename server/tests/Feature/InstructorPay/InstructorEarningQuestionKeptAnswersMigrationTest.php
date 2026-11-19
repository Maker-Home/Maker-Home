<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers that carry a line of earnings or an item of the queue of
 * instructor pay without its question (docs/design.md INS-7, QUE-2): the kept answers of
 * correctInstructorEarning, recordInstructorPayment, voidInstructorPayment and addQueueItemNote are removed,
 * and every other operation's are kept.
 */
final class InstructorEarningQuestionKeptAnswersMigrationTest extends TestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_651101_forget_the_kept_answers_without_the_question.php';

    public function test_the_kept_answers_that_carry_a_line_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['correctInstructorEarning', 'recordInstructorPayment', 'voidInstructorPayment', 'addQueueItemNote', 'createBlast'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['createBlast'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
