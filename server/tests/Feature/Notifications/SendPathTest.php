<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Notifications\Channel;
use App\Enums\People\SignInAddressResult;
use App\Listeners\Notifications\SendInsteadOfBounced;
use App\Services\JobQueue\QueuePayloads;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\QueuedJobTries;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\DB;
use Tests\Support\Notifications\ChosenPreferences;
use Tests\Support\Notifications\SentByAnotherRunLock;

/**
 * The send path (docs/design.md NTF-3, NTF-6, NTF-9, SLK-11, P8, INT-7): a transport that cannot take a
 * message now leaves it waiting and the job tries it again under the same idempotency key, falling back
 * only once the queue's tries would be spent, and on a job's last try a message made on that try is given
 * up too; a bounced notice goes on the next channel once; one
 * recipient that fails holds up nobody after it; nothing is sent inside a transaction; and a notice
 * that cannot be switched off reaches a channel that works when the chosen ones do not.
 */
final class SendPathTest extends NotificationsTestCase
{
    public function test_a_transport_briefly_unavailable_leaves_the_message_waiting_and_the_retry_sends_it_once(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->outbox->unavailable[$this->emailOf($person)] = 1;
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]);

        try {
            $this->listen($hook);
            $this->fail('The job is to be tried again.');
        } catch (MessageNotYetSent) {
        }
        $this->assertSame([['email', 'waiting']], $this->channelStates($person), 'The message waits, and the next channel is not tried.');
        $this->assertSame([], $this->outbox->to($account));

        $this->listen($hook);

        $this->assertSame([['email', 'sent']], $this->channelStates($person));
        $carried = $this->outbox->to($this->emailOf($person));
        $this->assertCount(1, $carried);
        $this->assertSame($this->messagesOf($person)[0]->public_id, $carried[0]->idempotencyKey, 'The retry hands it over under the same key.');
        $this->assertSame([], $this->outbox->to($account), 'Nothing went twice.');
    }

    public function test_a_transport_unavailable_until_the_job_queues_tries_are_spent_falls_back_to_the_next_channel(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->outbox->unavailable[$this->emailOf($person)] = 10;
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]);
        try {
            $this->listen($hook);
        } catch (MessageNotYetSent) {
        }

        $this->travelTo(now()->addHour());
        $this->listen($hook);

        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account));
    }

    public function test_on_the_jobs_last_try_a_fallback_channel_first_recorded_then_fails_and_never_waits(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->outbox->unavailable[$this->emailOf($person)] = 10;
        $this->outbox->unavailable[$account] = 10;
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]);
        $try = $this->app->make(QueuedJobTries::class);

        $try->start(2, 5);
        try {
            $this->listen($hook);
            $this->fail('Before the last try the job is to be tried again.');
        } catch (MessageNotYetSent) {
        }
        $waiting = $this->channelStates($person);
        $try->start(5, 5);
        $this->listen($hook);
        $try->ended();

        $this->assertSame([['email', 'waiting']], $waiting);
        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'failed']], $this->channelStates($person), 'The fallback recorded on the last try fails there and waits for no retry.');
    }

    public function test_a_message_first_recorded_on_the_jobs_last_try_is_given_up_and_nothing_is_left_waiting(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->outbox->unavailable[$this->emailOf($person)] = 10;
        $this->outbox->unavailable[$account] = 10;
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]);
        $tries = $this->app->make(QueuedJobTries::class);
        for ($attempt = 1; $attempt < QueuePayloads::TRIES; $attempt++) {
            $tries->start($attempt, QueuePayloads::TRIES);
            try {
                $this->listen($hook);
                $this->fail('The job is to be tried again.');
            } catch (MessageNotYetSent) {
            } finally {
                $tries->ended();
            }
        }
        $this->assertSame([['email', 'waiting']], $this->channelStates($person));

        $tries->start(QueuePayloads::TRIES, QueuePayloads::TRIES);
        try {
            $this->listen($hook);
        } finally {
            $tries->ended();
        }

        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'failed']], $this->channelStates($person), 'On the last try the message made then is given up too, not left waiting.');
    }

    public function test_a_message_another_run_sent_while_this_run_waited_for_its_lock_is_not_handed_over_again(): void
    {
        $email = $this->transport();
        $person = $this->people->person();
        $this->swap(NamedLock::class, new SentByAnotherRunLock($this->app->make(NamedLock::class), $this->app->make(MessageRecords::class), (int) $email->recordId));

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame(0, $this->outbox->attempts, 'Read again under the lock, the message is found sent, and the transport is handed nothing.');
        $this->assertSame([['email', 'sent']], $this->channelStates($person));
        $this->assertSame('sent-by-another-run', $this->messagesOf($person)[0]->external_message_ref);
    }

    public function test_the_tries_of_a_job_are_read_from_the_job_a_worker_starts(): void
    {
        $tries = new QueuedJobTries;
        $job = new FakeJob;
        $job->attempts = QueuePayloads::TRIES;

        $tries->starting(new JobProcessing('database', $job));
        $this->assertFalse($tries->onLastTry(), 'A job that sets no bound has no last try.');
        $tries->start(QueuePayloads::TRIES - 1, QueuePayloads::TRIES);
        $this->assertFalse($tries->onLastTry());
        $tries->start(QueuePayloads::TRIES, QueuePayloads::TRIES);
        $this->assertTrue($tries->onLastTry());
        $tries->ended();
        $this->assertFalse($tries->onLastTry(), 'Outside a job nothing is known.');
    }

    public function test_a_bounced_notice_is_sent_on_the_next_channel_once(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $bounced = $this->messagesOf($person)[0];
        $this->assertContains(SendInsteadOfBounced::class, $this->app->make(HookListeners::class)->of(HookName::MessageBounced));

        $this->report((string) $bounced->external_message_ref, $this->emailOf($person), DeliveryReportType::Bounced, true);
        [$name, $about] = end($this->hooks->announced) ?: [null, []];
        $this->assertSame(HookName::MessageBounced, $name);
        $announced = $this->hook(HookName::MessageBounced, $about);
        $this->bounced($announced);
        $this->bounced($announced);

        $this->assertSame([['email', 'bounced'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account), 'Repeated, the hook sends it once.');
        $this->assertSame($bounced->parameterValues(), $this->messagesOf($person)[1]->parameterValues(), 'It is filled with the values the bounced one kept.');
    }

    public function test_a_bounced_notice_with_a_secret_value_is_not_sent_again(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $entry = $this->declareNotification(secretParameters: ['link']);
        $person = $this->people->person();
        $this->tieChat($person, $chat);
        $this->asJob(function () use ($entry, $person): void {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name], ['link' => 'https://example.org/secret']), $this->ids->next()->value);
        });
        $bounced = $this->messagesOf($person)[0];

        $this->report((string) $bounced->external_message_ref, $this->emailOf($person), DeliveryReportType::Bounced, true);
        [, $about] = end($this->hooks->announced) ?: [null, []];
        $this->bounced($this->hook(HookName::MessageBounced, $about));

        $this->assertSame([['email', 'bounced']], $this->channelStates($person), 'A link\'s secret is kept nowhere, so it is asked for again.');
    }

    public function test_one_recipient_that_fails_holds_up_nobody_after_it_and_the_job_is_tried_again(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($person, $this->emailOf($person)), 'A separate address takes messages once its link is pressed (MEM-21).');
        $signIns = $this->app->make(SignInAddressRepository::class);
        $old = (string) $signIns->findForPerson($person)?->value;
        $new = 'changed-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressResult::Changed, DB::transaction(fn (): SignInAddressResult => $signIns->changeOwnAddress($person, $new)));
        [, $about] = end($this->hooks->announced) ?: [null, []];
        $hook = $this->hook(HookName::SignInAddressChanged, $about);
        $this->outbox->unavailable[$old] = 1;

        try {
            $this->listen($hook);
            $this->fail('The first failure is thrown once every recipient was tried.');
        } catch (MessageNotYetSent) {
        }
        $this->assertCount(1, $this->outbox->to($new), 'The recipients after the one that failed were sent to.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)));
        $this->assertSame([], $this->outbox->to($old));

        $this->listen($hook);

        $this->assertCount(1, $this->outbox->to($old), 'The retry reaches the old address.');
        $this->assertCount(1, $this->outbox->to($new), 'and sends the others nothing twice.');
    }

    public function test_nothing_is_sent_inside_a_transaction(): void
    {
        $this->transport();
        $person = $this->people->person();
        $notifier = $this->app->make(Notifier::class);
        $entry = $this->declareNotification();

        try {
            DB::transaction(function () use ($notifier, $entry, $person): void {
                $notifier->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => 'x', 'link' => 'y']), $this->ids->next()->value);
            });
            $this->fail('A send inside a transaction is refused.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('outside any transaction', $refused->getMessage());
        }
        $this->assertSame([], $this->outbox->carried);
        $this->assertSame([], $this->messagesOf($person));
    }

    public function test_a_notice_that_cannot_be_switched_off_uses_its_own_channels_when_none_chosen_works(): void
    {
        $this->transport();
        $preferences = new ChosenPreferences;
        $preferences->channels['security.passwordChanged'] = [Channel::ChatDirectMessage];
        $this->swap(NotificationPreferences::class, $preferences);
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([['email', 'sent']], $this->channelStates($person), 'The person chose chat and has no chat account, so email carries it.');
    }

    public function test_a_notice_to_one_address_of_the_persons_goes_by_email_whatever_they_chose(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $preferences = new ChosenPreferences;
        $preferences->channels['people.merged'] = [Channel::ChatDirectMessage];
        $this->swap(NotificationPreferences::class, $preferences);
        $person = $this->people->person();
        $this->tieChat($person, $chat);
        $released = 'released-'.bin2hex(random_bytes(4)).'@example.org';

        $this->asJob(function () use ($person, $released): void {
            $this->app->make(Notifier::class)->send('people.merged', new NotificationTarget(Recipient::personAt($person, $released), ['name' => $person->display_name, 'organization' => 'x', 'when' => 'y']), $this->ids->next()->value);
        });

        $this->assertCount(1, $this->outbox->to($released));
    }

    /**
     * Run the bounce listener on a hook, in a worker as the system.
     *
     * @param  HookAnnouncement  $hook  The `message.bounced` hook.
     */
    private function bounced(HookAnnouncement $hook): void
    {
        $this->asJob(function () use ($hook): void {
            $this->app->make(SendInsteadOfBounced::class)->handle($hook);
        });
    }
}
