<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\AuditAction;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Payments\PaymentMethods;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;

/**
 * The database change that takes out requests to save a payment method
 * (database/migrations/2026_11_18_415101_take_out_requests_to_save_a_payment_method.php, docs/design.md
 * PAY-9), run on a database that still holds one: a request with its link exchanged for a token, a step of
 * its sequence waiting, a take and a note on its queue item, a changed wording, the link's lifetime set, a
 * kept answer, a waiting reminder and a message sent. After it, the table and those rows are gone, the trail
 * says each record went as the system's doing, the token is revoked, the message stands, and the method
 * saved through the link is still its person's saved method. Where something it has no rule for names a
 * request, it stops and changes nothing.
 *
 * The old rows are written with plain statements, inside the window the migrator opens, because no code
 * writes them any more, and inside a transaction the test rolls back.
 */
final class NoMethodRequestMigrationTest extends RecoveryTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_415101_take_out_requests_to_save_a_payment_method.php';

    public function test_a_request_and_what_it_left_go_through_the_audit_trail_and_the_message_and_the_method_stay(): void
    {
        $person = $this->people->person();
        $method = $this->savedFake($person, $this->plugin);
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(fn (): array => $this->oldRows($person->id));

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $this->assertFalse(Schema::hasTable('method_requests'));
            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $deleted = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:noMethodRequest' && $entry->action === AuditAction::Deleted) {
                    $deleted[$entry->recordType][] = $entry->recordPublicId;
                }
            }
            ksort($deleted);
            $this->assertSame([
                'linkExchange' => [$old['exchange']],
                'methodRequest' => [$old['request']],
                'notificationWording' => [$old['wording']],
                'queueItemNote' => [$old['note']],
                'queueItemTake' => [$old['take']],
                'setting' => [$old['setting']],
                'singlePurposeLink' => [$old['link']],
            ], ApiTestCase::withoutTags($deleted), 'Each record a request left is deleted through the audit trail, as the system\'s doing.');
            $this->assertTrue((bool) DB::table('oauth_access_tokens')->where('id', $old['token'])->value('revoked'), 'The token the link was exchanged for is revoked.');
            $this->assertSame(1, DB::table('sign_in_sessions')->where('public_id', $old['session'])->count(), 'The session stays on record.');
            $this->assertSame(0, DB::table('notification_step_sends')->where('public_id', $old['waitingStep'])->count(), 'A step not yet sent goes.');
            $this->assertSame(1, DB::table('notification_step_sends')->where('public_id', $old['otherStep'])->count(), 'A step of another sequence stays.');
            $this->assertSame(0, DB::table('idempotency_keys')->where('key', $old['answerKey'])->count(), 'The kept answer goes.');
            $this->assertSame(0, DB::table('jobs')->where('id', $old['job'])->count(), 'The waiting reminder goes.');
            $this->assertSame(1, DB::table('jobs')->where('id', $old['otherJob'])->count(), 'A waiting job of another class stays.');
            $this->assertSame(1, DB::table('messages')->where('public_id', $old['message'])->count(), 'The message sent stands.');
            $this->assertSame($method->id, $this->app->make(PaymentMethods::class)->savedFor($person)?->id, 'The method saved through the link is still the person\'s saved method.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_it_stops_and_changes_nothing_where_a_request_is_named_where_it_has_no_rule(): void
    {
        $person = $this->people->person();
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(fn (): array => $this->oldRows($person->id));
            $now = now();
            $window->during(fn (): bool => DB::table('queue_item_notes')->insert(['public_id' => $this->unknownId()->value, 'queue_key' => 'leaving', 'record_type' => 'methodRequest', 'record_reference' => $old['request'], 'person_id' => $person->id, 'text' => 'Elsewhere.', 'created_at' => $now, 'updated_at' => $now]));

            try {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
                $this->fail('The migration runs on where a request is named with no rule.');
            } catch (\RuntimeException $stopped) {
                $this->assertStringContainsString('1 queue item note(s) on a queue other than Payments to recover', $stopped->getMessage());
            }

            $this->assertSame(1, DB::table('method_requests')->where('public_id', $old['request'])->count(), 'The request stays.');
            $this->assertSame(1, DB::table('single_purpose_links')->where('public_id', $old['link'])->count(), 'Its link stays.');
            $this->assertSame(1, DB::table('notification_step_sends')->where('public_id', $old['waitingStep'])->count(), 'Its step stays.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Build the table of requests and write a request with what it left, and some rows that are not its.
     *
     * @param  int  $personKey  The person asked.
     * @return array{otherJob: int, request: string, link: string, exchange: string, session: string, token: string, waitingStep: string, otherStep: string, take: string, note: string, wording: string, setting: string, answerKey: string, job: int, message: string}
     */
    private function oldRows(int $personKey): array
    {
        Schema::create('method_requests', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('reason');
            $table->foreignId('requested_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('requested_at', 6);
            $table->timestampsTz(6);
        });
        $now = now();
        $id = fn (): string => $this->unknownId()->value;
        $request = $id();
        DB::table('method_requests')->insert(['public_id' => $request, 'person_id' => $personKey, 'reason' => 'cardNotTakenOver', 'requested_by_person_id' => null, 'requested_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $link = $id();
        $linkKey = DB::table('single_purpose_links')->insertGetId(['public_id' => $link, 'type' => 'saveMethod', 'subject' => $request, 'person_id' => $personKey, 'address' => null, 'fingerprint' => hash('sha256', $link), 'expires_at' => $now->copy()->addDays(30), 'created_at' => $now, 'updated_at' => $now]);
        $session = $id();
        $sessionKey = DB::table('sign_in_sessions')->insertGetId(['public_id' => $session, 'person_id' => $personKey, 'type' => 'link', 'device' => 'A link', 'made_from_address' => '192.0.2.1', 'created_at' => $now, 'updated_at' => $now]);
        $exchange = $id();
        DB::table('link_exchanges')->insert(['public_id' => $exchange, 'single_purpose_link_id' => $linkKey, 'sign_in_session_id' => $sessionKey, 'created_at' => $now, 'updated_at' => $now]);
        $token = bin2hex(random_bytes(40));
        DB::table('oauth_access_tokens')->insert(['id' => $token, 'user_id' => $session, 'client_id' => 'sample', 'name' => 'saveMethod', 'scopes' => '["saveMethodLink"]', 'revoked' => false, 'created_at' => $now, 'updated_at' => $now, 'expires_at' => $now->copy()->addHour()]);
        $step = static function (string $publicId, string $sequence, string $subject) use ($now): string {
            DB::table('notification_step_sends')->insert(['public_id' => $publicId, 'sequence_key' => $sequence, 'subject_id' => $subject, 'step' => 1, 'started_at' => $now]);

            return $publicId;
        };
        $waitingStep = $step($id(), 'recovery.methodRequest', $request);
        $otherStep = $step($id(), 'recovery.dues', $id());
        $take = $id();
        DB::table('queue_item_takes')->insert(['public_id' => $take, 'queue_key' => 'paymentsToRecover', 'record_type' => 'methodRequest', 'record_reference' => $request, 'person_id' => $personKey, 'taken_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $note = $id();
        DB::table('queue_item_notes')->insert(['public_id' => $note, 'queue_key' => 'paymentsToRecover', 'record_type' => 'methodRequest', 'record_reference' => $request, 'person_id' => $personKey, 'text' => 'Called them.', 'created_at' => $now, 'updated_at' => $now]);
        $wording = $id();
        DB::table('notification_wordings')->insert(['public_id' => $wording, 'notification_key' => 'recovery.methodRequested', 'version' => 'long', 'subject' => 'Please save a card', 'body' => 'Hello {name}.', 'created_at' => $now, 'updated_at' => $now]);
        $setting = $id();
        DB::table('settings')->where('name', 'saveMethodLinkSeconds')->delete();
        DB::table('settings')->insert(['public_id' => $setting, 'name' => 'saveMethodLinkSeconds', 'value' => '86400', 'encrypted_value' => null, 'created_at' => $now, 'updated_at' => $now]);
        $answerKey = $id();
        DB::table('idempotency_keys')->insert(['caller' => 'session:'.$session, 'operation_id' => 'startMethodRequests', 'key' => $answerKey, 'request_fingerprint' => str_repeat('a', 64), 'status' => 202, 'content_type' => 'application/json', 'body' => '{}', 'created_at' => $now]);
        $job = (int) DB::table('jobs')->insertGetId(['queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\Recovery\\SendMethodRequestReminder', 'data' => []], JSON_THROW_ON_ERROR), 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now->getTimestamp(), 'created_at' => $now->getTimestamp()]);
        // Another waiting job, whose payload holds an escaped NUL as a serialized job's does: it is neither read as JSON nor taken.
        $otherJob = (int) DB::table('jobs')->insertGetId(['queue' => 'default', 'payload' => '{"displayName":"App\\\\Jobs\\\\Other","data":{"command":"O:5:\\"Other\\":1:{s:8:\\"\\u0000*\\u0000note\\";N;}"}}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now->getTimestamp(), 'created_at' => $now->getTimestamp()]);
        $message = $id();
        DB::table('messages')->insert(['public_id' => $message, 'person_id' => $personKey, 'notification_key' => 'recovery.methodRequested', 'channel' => 'email', 'address' => 'asked@example.org', 'state' => 'sent', 'state_changed_at' => $now, 'sent_at' => $now, 'parameters' => '{}', 'dedupe_key' => $id(), 'created_at' => $now, 'updated_at' => $now, 'test' => false]);

        return ['otherJob' => $otherJob, 'request' => $request, 'link' => $link, 'exchange' => $exchange, 'session' => $session, 'token' => $token, 'waitingStep' => $waitingStep, 'otherStep' => $otherStep, 'take' => $take, 'note' => $note, 'wording' => $wording, 'setting' => $setting, 'answerKey' => $answerKey, 'job' => $job, 'message' => $message];
    }
}
