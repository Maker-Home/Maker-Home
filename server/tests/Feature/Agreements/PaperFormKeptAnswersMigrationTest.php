<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the paper form's kept answers (database/migrations/2026_11_19_505101_forget_the_kept_answers_of_the_paper_form.php,
 * docs/design.md AGR-7): the kept answers of recording a paper signature, whose answer changed shape, are
 * removed, and every other operation's are kept.
 */
final class PaperFormKeptAnswersMigrationTest extends TestCase
{
    public function test_the_kept_answers_of_the_paper_form_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path('database/migrations/2026_11_19_505101_forget_the_kept_answers_of_the_paper_form.php');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['recordPaperSignature', 'signAgreement', 'readSession'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['readSession', 'signAgreement'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
