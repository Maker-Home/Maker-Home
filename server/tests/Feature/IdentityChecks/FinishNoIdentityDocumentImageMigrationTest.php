<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;

/**
 * The database change that finishes keeping no image of an identity document
 * (database/migrations/2026_11_18_405101_finish_keeping_no_image_of_an_identity_document.php, docs/design.md
 * MEM-18): the answers kept for a repeat of recordIdentityCheck are forgotten while another operation's
 * stay.
 *
 * The old rows are written with plain statements, inside the window the migrator opens, because no code
 * writes them any more, and inside a transaction the test rolls back.
 */
final class FinishNoIdentityDocumentImageMigrationTest extends IdentityChecksTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_405101_finish_keeping_no_image_of_an_identity_document.php';

    public function test_the_kept_answers_of_recording_a_check_are_forgotten(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $now = now();
            $marker = 'k-'.bin2hex(random_bytes(4));
            foreach (['recordIdentityCheck', 'createSession'] as $operation) {
                $window->during(static fn (): bool => DB::table('idempotency_keys')->insert(['caller' => 'someone', 'operation_id' => $operation, 'key' => $marker, 'request_fingerprint' => 'f', 'status' => 201, 'body' => '{"identityCheck":{"hasImage":false}}', 'created_at' => $now]));
            }

            $this->migrate($window);

            $this->assertSame(0, DB::table('idempotency_keys')->where('key', $marker)->where('operation_id', 'recordIdentityCheck')->count(), 'The answer of the shape of before is forgotten.');
            $this->assertSame(1, DB::table('idempotency_keys')->where('key', $marker)->where('operation_id', 'createSession')->count(), 'Another operation\'s answer stays.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Run the migration inside the window the migrator opens.
     *
     * @param  MigrationWindow  $window  The window.
     */
    private function migrate(MigrationWindow $window): void
    {
        $window->during(static function (): void {
            (require database_path('migrations/'.self::MIGRATION))->up();
        });
    }
}
