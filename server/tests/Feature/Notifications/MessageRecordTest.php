<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use Illuminate\Support\Facades\DB;

/**
 * What the record of a message keeps (docs/design.md MSG-8, R42, LOG-3, SEC-32): the notification, the
 * channel, the state and the plain parameters, and never a secret parameter such as a link's secret:
 * not in the record, not in the audit trail and not in the log, while the message the transport carries
 * has it. Text a person wrote is escaped in the message's HTML form.
 */
final class MessageRecordTest extends NotificationsTestCase
{
    public function test_no_record_audit_entry_or_log_line_holds_a_secret_parameter(): void
    {
        $this->transport();
        $entry = $this->declareNotification(secretParameters: ['link']);
        $person = $this->people->person();
        $secret = 'https://example.org/link/'.bin2hex(random_bytes(16));
        $target = new NotificationTarget(Recipient::person($person), ['name' => $person->name], ['link' => $secret]);

        $this->asJob(function () use ($entry, $target): void {
            $this->app->make(Notifier::class)->send($entry->key, $target, $this->ids->next()->value);
        });

        $carried = $this->outbox->to($this->emailOf($person));
        $this->assertCount(1, $carried);
        $this->assertStringContainsString($secret, $carried[0]->text, 'The message carries the link.');
        $message = $this->messagesOf($person)[0];
        $this->assertSame(['name' => $person->name], $message->parameterValues(), 'The record keeps the plain parameters alone.');
        $needle = substr($secret, -32);
        foreach (['messages', 'audit_entries', 'audit_sensitive_values'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($needle, (string) json_encode($row), "No row of {$table} holds the secret.");
            }
        }
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_kind', 'message')->where('record_public_id', $message->public_id)->count(), 'The message was written through the audit path.');
        $this->assertNotSame([], $this->log->entries());
        $this->assertStringNotContainsString($needle, (string) json_encode($this->log->entries()), 'No log line holds the secret.');
    }

    public function test_text_a_person_wrote_is_escaped_in_the_html_form_and_on_chat(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $entry = $this->declareNotification();
        $person = $this->people->person(name: 'Sample <b>Bold</b> & Co');
        $account = $this->tieChat($person, $chat);
        $this->outbox->refused[] = $this->emailOf($person);
        $target = new NotificationTarget(Recipient::person($person), ['name' => $person->name, 'link' => '<script>x</script>']);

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
        $this->assertSame('Hello Sample &lt;b&gt;Bold&lt;/b&gt; &amp; Co. Open &lt;script&gt;x&lt;/script&gt;.', $this->outbox->to($account)[0]->text);
    }
}
