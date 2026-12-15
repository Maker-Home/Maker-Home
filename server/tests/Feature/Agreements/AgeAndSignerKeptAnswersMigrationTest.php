<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration that forgets the kept answers without the age and signer fields
 * (database/migrations/2026_11_19_507101_forget_the_kept_answers_without_the_age_and_signer_fields.php,
 * docs/design.md AGR-8, MEM-22, EVT-9): the kept answers of the seven operations whose answer gained a
 * field are removed, and every other operation's are kept.
 */
final class AgeAndSignerKeptAnswersMigrationTest extends TestCase
{
    public function test_the_kept_answers_of_the_seven_operations_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        $forgotten = ['createPerson', 'signAgreement', 'recordPaperSignature', 'createSignatureRequest', 'createPersonSignatureRequest', 'signSignatureRequestAgreement', 'checkInRegistration'];
        DB::beginTransaction();
        try {
            $migration = require base_path('database/migrations/2026_11_19_507101_forget_the_kept_answers_without_the_age_and_signer_fields.php');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now, $forgotten): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach ([...$forgotten, 'registerForSession', 'changePerson'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['changePerson', 'registerForSession'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
