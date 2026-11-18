<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;

/**
 * The database change that takes out the failed jobs of requests to save a payment method
 * (database/migrations/2026_11_18_417301_take_out_failed_jobs_of_requests_to_save_a_payment_method.php,
 * docs/design.md PAY-9): a failed job of each of the two removed classes goes, and a failed job of another
 * class, whose payload holds an escaped NUL as a serialized job's does, stays.
 *
 * The rows are written with plain statements, inside a transaction the test rolls back.
 */
final class NoMethodRequestFailedJobsMigrationTest extends RecoveryTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_417301_take_out_failed_jobs_of_requests_to_save_a_payment_method.php';

    public function test_the_failed_jobs_of_the_two_removed_classes_go_and_another_stays(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $reminder = $this->failedJob(json_encode(['displayName' => 'App\\Jobs\\Recovery\\SendMethodRequestReminder', 'data' => []], JSON_THROW_ON_ERROR));
            $saved = $this->failedJob(json_encode(['displayName' => 'App\\Jobs\\Recovery\\SendMethodSavedNotice', 'data' => []], JSON_THROW_ON_ERROR));
            $other = $this->failedJob('{"displayName":"App\\\\Jobs\\\\Other","data":{"command":"O:5:\\"Other\\":1:{s:8:\\"\\u0000*\\u0000note\\";N;}"}}');

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $this->assertSame(0, DB::table('failed_jobs')->whereIn('id', [$reminder, $saved])->count(), 'The failed jobs of the two removed classes go.');
            $this->assertSame(1, DB::table('failed_jobs')->where('id', $other)->count(), 'A failed job of another class stays.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write a failed job with this payload.
     *
     * @param  string  $payload  The payload's text.
     * @return int Its key.
     */
    private function failedJob(string $payload): int
    {
        return (int) DB::table('failed_jobs')->insertGetId(['uuid' => $this->unknownId()->value, 'connection' => 'database', 'queue' => 'default', 'payload' => $payload, 'exception' => 'It failed.', 'failed_at' => now()]);
    }
}
