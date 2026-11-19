<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers without a registration's event start
 * (database/migrations/2026_11_19_572101_forget_the_kept_answers_without_the_event_start.php,
 * docs/design.md ADM-2, EVT-7): the kept answers of the four operations whose answer gained the field
 * are removed, and every other operation's are kept.
 */
final class EventStartKeptAnswersMigrationTest extends TestCase
{
    public function test_the_kept_answers_of_the_four_operations_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        $forgotten = ['registerForEvent', 'registerPersonForEvent', 'cancelEventRegistration', 'reissueRegistrationPass'];
        DB::beginTransaction();
        try {
            $migration = require base_path('database/migrations/2026_11_19_572101_forget_the_kept_answers_without_the_event_start.php');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now, $forgotten): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach ([...$forgotten, 'checkInRegistration', 'changePerson'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['changePerson', 'checkInRegistration'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
