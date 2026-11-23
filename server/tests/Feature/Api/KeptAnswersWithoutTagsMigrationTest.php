<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets every kept answer (docs/design.md API-26, API-4): each holds the shape of
 * before, without the version tag every record of an answer now carries, so a repeat is tried afresh.
 */
final class KeptAnswersWithoutTagsMigrationTest extends TestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_699101_forget_every_kept_answer_without_its_tags.php';

    public function test_every_kept_answer_is_forgotten(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['createBroadcast', 'recordInstructorPayment', 'publishDocumentVersion'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{"id":"Kq7mZx2NvR9tLb4WpY8sHd"}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(0, DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->count());
        } finally {
            DB::rollBack();
        }
    }
}
