<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Jobs\Hooks\RunHookListener;
use App\Listeners\Notifications\SendHookNotifications;
use App\Services\JobQueue\QueuePayloads;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Notifications\SecretReceivers;

/**
 * What the record of a message keeps (docs/design.md MSG-8, R42, LOG-3, SEC-32): the notification, the
 * channel, the state and the plain parameters, and never a secret parameter such as a link's secret:
 * not in the record, not in the audit trail and not in the log, while the message the transport carries
 * has it, on the path that succeeds, when a transport refuses and the next channel carries it, and when
 * every transport throws until the hook's job has spent its tries. Text a person wrote is escaped in the message's HTML form, and handed to a chat transport
 * as written, for the transport to escape.
 */
final class MessageRecordTest extends NotificationsTestCase
{
    public function test_no_record_audit_entry_or_log_line_holds_a_secret_parameter(): void
    {
        $this->transport();
        $entry = $this->declareNotification(secretParameters: ['link']);
        $person = $this->people->person();
        $secret = 'https://example.org/link/'.bin2hex(random_bytes(16));
        $target = new NotificationTarget(Recipient::person($person), ['name' => $person->display_name], ['link' => $secret]);

        $this->asJob(function () use ($entry, $target): void {
            $this->app->make(Notifier::class)->send($entry->key, $target, $this->ids->next()->value);
        });

        $carried = $this->outbox->to($this->emailOf($person));
        $this->assertCount(1, $carried);
        $this->assertStringContainsString($secret, $carried[0]->text, 'The message carries the link.');
        $message = $this->messagesOf($person)[0];
        $this->assertSame(['name' => $person->display_name], ApiTestCase::withoutTags($message->parameterValues()), 'The record keeps the plain parameters alone.');
        $needle = substr($secret, -32);
        foreach (['messages', 'audit_entries', 'audit_sensitive_values'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($needle, (string) json_encode($row), "No row of {$table} holds the secret.");
            }
        }
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_type', 'message')->where('record_public_id', $message->public_id)->count(), 'The message was written through the audit path.');
        $this->assertNotSame([], $this->log->entries());
        $this->assertStringNotContainsString($needle, (string) json_encode($this->log->entries()), 'No log line holds the secret.');
    }

    public function test_no_secret_is_kept_when_a_transport_refuses_and_the_next_channel_carries_it(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $entry = $this->declareNotification(secretParameters: ['link']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->outbox->refused[] = $this->emailOf($person);
        $secret = 'https://example.org/link/'.bin2hex(random_bytes(16));

        $this->asJob(function () use ($entry, $person, $secret): void {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name], ['link' => $secret]), $this->ids->next()->value);
        });

        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertStringContainsString($secret, $this->outbox->to($account)[0]->text, 'The next channel carries the link.');
        $this->assertNoSecretKept(substr($secret, -32));
    }

    public function test_no_secret_is_kept_when_every_transport_throws_until_the_hooks_job_runs_out_of_tries(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $secret = 'https://example.org/link/'.bin2hex(random_bytes(16));
        $this->app->instance(SecretReceivers::class, new SecretReceivers($person, $secret));
        $entry = new NotificationEntry(
            key: 'test.secret'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::PersonUpdated,
            receivers: SecretReceivers::class,
            audience: Audience::Person,
            group: NotificationGroup::BillingAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Open {link}.'), Wording::short('Open {link}.')],
            samples: ['name' => 'Sample Person', 'link' => 'https://example.org/sample'],
            secretParameters: ['link'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);
        $this->outbox->throwing = [$this->emailOf($person), $account];
        $queue = 'test-'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new RunHookListener(SendHookNotifications::class, $this->hook(HookName::PersonUpdated, ['personId' => $person->public_id])))->onQueue($queue)));

        for ($attempt = 1; $attempt <= QueuePayloads::TRIES; $attempt++) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
            $this->assertSame(0, $exitCode, $output);
            $waiting = DB::table('jobs')->where('queue', $queue)->first();
            if ($waiting !== null) {
                $this->travelTo(now()->setTimestamp((int) $waiting->available_at));
            }
        }

        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count(), 'The job has no try left.');
        $this->assertSame(0, DB::table('failed_jobs')->where('queue', $queue)->count(), 'Its last try gave the messages up, so it ended.');
        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'failed']], $this->channelStates($person), 'On the job\'s last try email was given up, and so was the next channel, tried first on that try: nothing waits for a try that never comes.');
        $this->assertGreaterThan(0, DB::table('plugin_faults')->count(), 'Each throw was recorded as a fault.');
        $this->assertSame([], $this->outbox->carried);
        $this->assertNoSecretKept(substr($secret, -32));
    }

    public function test_text_a_person_wrote_is_escaped_in_the_html_form_and_chat_is_handed_it_as_written(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $entry = $this->declareNotification();
        $person = $this->knownPerson('Sample <b>Bold</b> & Co');
        $account = $this->tieChat($person, $chat);
        $this->outbox->refused[] = $this->emailOf($person);
        $target = new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, 'link' => '<script>x</script>']);

        $this->asJob(function () use ($entry, $target): void {
            $this->app->make(Notifier::class)->send($entry->key, $target, $this->ids->next()->value);
        });
        $this->outbox->refused = [];
        $this->asJob(function () use ($entry, $target): void {
            $this->app->make(Notifier::class)->send($entry->key, $target, $this->ids->next()->value);
        });

        $email = $this->outbox->to($this->emailOf($person))[0];
        $this->assertSame('Hello Sample &lt;b&gt;Bold&lt;/b&gt; &amp; Co. Open &lt;script&gt;x&lt;/script&gt;.', $email->html);
        $this->assertSame('About Sample <b>Bold</b> & Co', $email->subject, 'A subject is plain text.');
        $this->assertSame('Hello Sample <b>Bold</b> & Co. Open <script>x</script>.', $this->outbox->to($account)[0]->text, 'Chat is handed plain text, which its transport escapes for its product (R82).');
    }

    /**
     * Assert that nothing kept holds a secret: not the messages, the audit trail, the plugin faults,
     * the failed jobs, the hook outbox, the stored log or the log of this test.
     *
     * @param  string  $needle  The part of the secret looked for.
     */
    private function assertNoSecretKept(string $needle): void
    {
        foreach (['messages', 'audit_entries', 'audit_sensitive_values', 'plugin_faults', 'failed_jobs', 'hook_outbox', 'log_entries'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($needle, (string) json_encode($row), "No row of {$table} holds the secret.");
            }
        }
        $this->assertStringNotContainsString($needle, (string) json_encode($this->log->entries()), 'No log line holds the secret.');
    }
}
