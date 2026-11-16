<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Contracts\Notifications\Notifier;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * What a first-party frontend passes on for a reauthentication is kept nowhere (docs/design.md LOG-3, SEC-19,
 * SEC-20): a password, the password in use, a recovery code and a link's secret, sent right, wrong and to
 * a collaborator that fails, are in no log line, no exception as reported, no audit entry, no security
 * event, no kept answer, no job and no browser's session, and not in the answer drawn with debug on.
 */
final class NothingSecretKeptTest extends FrontendReauthenticationTestCase
{
    /** The working and record tables a secret could reach. */
    private const array TABLES = ['audit_entries', 'security_events', 'idempotency_keys', 'jobs', 'failed_jobs', 'hook_outbox', 'log_entries', 'sign_in_links'];

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_passwords_and_codes_sent_right_and_wrong_are_kept_nowhere(): void
    {
        $plain = $this->browser();
        $reauthenticationId = (string) $this->begin($plain)->json('id');
        $this->dialog($plain, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => 'a wrong password typed here'])->assertStatus(400);
        $this->dialog($plain, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);
        $factor = $this->browser(secondFactor: true);
        $codes = $this->recoveryCodes($factor['person']);
        $changeId = (string) $this->begin($factor, 'changeOwnPassword', ['personId' => $factor['person']->public_id])->json('id');
        $this->dialog($factor, "/frontendReauthentications/{$changeId}/answers", ['way' => 'recoveryCode', 'answer' => 'wrong-recovery-code', 'passwordInUse' => self::PASSWORD])->assertStatus(400);
        $this->dialog($factor, "/frontendReauthentications/{$changeId}/answers", ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => self::PASSWORD])->assertStatus(204);

        $this->assertKeptNowhere([self::PASSWORD, 'a wrong password typed here', 'wrong-recovery-code', $codes[0]]);
    }

    public function test_a_links_secret_opened_and_pressed_is_kept_nowhere_but_the_link_itself(): void
    {
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $browser['person']));
        $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => $secret])->assertStatus(200);
        $this->dialog($browser, '/frontendReauthentications/linkPresses')->assertStatus(200);
        $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => $secret])->assertStatus(422);

        $this->assertKeptNowhere([$secret]);
    }

    public function test_a_collaborator_that_fails_with_a_password_in_hand_reports_no_password_with_debug_on(): void
    {
        $this->app->make('config')->set('app.debug', true);
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $this->app->instance(Hasher::class, new ThrowingHasher);
        $this->app->instance('hash', new ThrowingHasher);

        $failed = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);

        $failed->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $this->assertStringNotContainsString(self::PASSWORD, (string) $failed->getContent());
        $this->assertNotSame([], $this->log->entries(), 'The failure is reported.');
        $this->assertKeptNowhere([self::PASSWORD]);
    }

    public function test_a_collaborator_that_fails_with_a_link_in_hand_reports_no_secret(): void
    {
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $failing = new FailingNotifier;
        $this->app->instance(Notifier::class, $failing);

        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(500);

        $this->assertCount(1, $failing->links, 'The link reached the notifier.');
        $this->assertKeptNowhere([self::secretOf($failing->links[0])]);
    }

    /**
     * Assert no value appears in the log, in the tables a secret could reach, or in a browser's session.
     *
     * @param  list<string>  $values  The secrets sent or made.
     */
    private function assertKeptNowhere(array $values): void
    {
        $logged = (string) json_encode($this->log->entries(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        $places = ['the log' => $logged];
        foreach (self::TABLES as $table) {
            $places[$table] = (string) json_encode(DB::table($table)->get()->all());
        }
        $places['the browsers\' sessions'] = implode("\n", $this->sessionsHeld());
        foreach ($values as $value) {
            $this->assertNotSame('', $value);
            foreach ($places as $place => $text) {
                $this->assertStringNotContainsString($value, $text, "A secret sent is not in {$place}.");
            }
        }
    }
}
