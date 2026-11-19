<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that answers a document in one shape (database/migrations/2026_11_19_496101_answer_a_document_in_one_shape.php,
 * docs/design.md API-25): the kept answers of making a document and of publishing a version of one, whose
 * answers changed shape, are removed, and every other operation's are kept.
 */
final class DocumentOneShapeMigrationTest extends TestCase
{
    public function test_the_kept_answers_of_the_two_operations_whose_answer_changed_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path('database/migrations/2026_11_19_496101_answer_a_document_in_one_shape.php');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['createDocument', 'publishDocumentVersion', 'changeDocument', 'readEvent'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['changeDocument', 'readEvent'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
