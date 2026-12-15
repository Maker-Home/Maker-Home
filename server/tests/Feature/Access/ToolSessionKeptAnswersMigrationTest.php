<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers of making a tool and adding hardware (docs/design.md ACC-9,
 * HW-7): the kept answers of createTool, addHardware and createArea, whose answers changed shape, are
 * removed, and every other operation's are kept.
 */
final class ToolSessionKeptAnswersMigrationTest extends TestCase
{
    /** The migration's file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_717101_forget_the_kept_answers_of_making_a_tool_and_adding_hardware.php';

    public function test_the_kept_answers_of_its_operations_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['createTool', 'addHardware', 'createArea', 'createCertification', 'createProgram'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['createCertification', 'createProgram'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
