<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\HookAnnouncer;
use App\Support\Api\RefusingHookAnnouncer;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;

/**
 * The new password sent to changeOwnPassword is kept nowhere but as the password's hash (docs/design.md
 * LOG-3, SEC-62, API-13): sent right, sent and refused, and sent while a collaborator throws, with the
 * server's debug pages on for that one, it is in no answer, no log line, no exception as reported with its
 * trace, no audit entry, no stored log, no security event, no hook, no kept idempotency answer, no job and
 * no browser's session.
 */
final class NothingSecretKeptTest extends FrontendSecurityTestCase
{
    /** The tables a value could be kept in. */
    private const array TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'security_events', 'hook_outbox', 'idempotency_keys', 'jobs', 'failed_jobs'];

    public function test_a_new_password_sent_right_or_refused_is_kept_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $browser = $this->throughFrontend();
        $path = $this->pathOf($browser['person'], 'password');
        $right = 'a right new password '.bin2hex(random_bytes(6));
        $refused = 'Sh'.bin2hex(random_bytes(2));
        $this->proven($browser['session'], 'changeOwnPassword', $browser['person']);

        $answers = [
            $this->callOperation('PUT', $path, ['password' => $refused], $browser['headers']),
            $this->callOperation('PUT', $path, ['password' => $right], $browser['headers']),
        ];

        $this->assertSame([400, 204], array_map(static fn (TestResponse $answer): int => $answer->getStatusCode(), $answers));
        $this->assertNotSame([], $log->entries());
        foreach ([$right, $refused] as $secret) {
            $this->assertKeptNowhere($secret, $answers, $log);
        }
    }

    public function test_a_new_password_sent_while_a_collaborator_throws_with_debug_pages_on_is_kept_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $browser = $this->throughFrontend();
        $failing = 'a failing new password '.bin2hex(random_bytes(6));
        $this->proven($browser['session'], 'changeOwnPassword', $browser['person']);
        $this->app->instance(HookAnnouncer::class, new RefusingHookAnnouncer);
        $this->app->make('config')->set('app.debug', true);

        $answer = $this->callOperation('PUT', $this->pathOf($browser['person'], 'password'), ['password' => $failing], $browser['headers']);

        $answer->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $reported = array_filter($log->entries(), static fn (array $entry): bool => array_any($entry['context'], static fn (mixed $value): bool => $value instanceof \Throwable));
        $this->assertNotSame([], $reported, 'The failure was reported with its exception.');
        $this->assertKeptNowhere($failing, [$answer], $log);
    }

    /**
     * Assert a value is in none of the places it must never be kept.
     *
     * @param  string  $secret  The value sent.
     * @param  list<TestResponse<Response>>  $answers  The answers given.
     * @param  MemoryLogger  $log  The log written.
     */
    private function assertKeptNowhere(string $secret, array $answers, MemoryLogger $log): void
    {
        foreach ($answers as $answer) {
            $this->assertStringNotContainsString($secret, (string) $answer->getContent(), 'No answer carries it.');
            $this->assertStringNotContainsString($secret, (string) json_encode($answer->headers->all()), 'No header carries it.');
        }
        foreach ($log->entries() as $entry) {
            $this->assertStringNotContainsString($secret, $entry['message'], 'No log line says it.');
            foreach ($entry['context'] as $value) {
                $text = $value instanceof \Throwable ? $value->getMessage().$value->getTraceAsString().json_encode($value->getTrace()) : json_encode($value);
                $this->assertStringNotContainsString($secret, (string) $text, 'No log line\'s context, and no exception as reported, carries it.');
            }
        }
        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($secret, (string) json_encode($row), "No row of {$table} holds it.");
            }
        }
        foreach (DB::table('sessions')->pluck('payload') as $payload) {
            $this->assertStringNotContainsString($secret, (string) base64_decode((string) $payload, true), 'No browser\'s session holds it.');
        }
    }
}
