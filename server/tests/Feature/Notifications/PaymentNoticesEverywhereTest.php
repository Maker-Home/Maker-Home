<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Channel;
use App\Enums\People\SuppressionReason;
use App\Enums\SettingGroup;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Models\People\Person;
use App\Services\Billing\BillingNotices;
use App\Services\Ledger\LedgerNotices;
use App\Services\Notifications\Sequences;
use App\Services\Notifications\SuppressionListService;
use App\Services\PaymentReports\DisputeNotices;
use App\Services\Recovery\RecoveryCaseStillOpen;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Billing\CardExpiringReason;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationSequences;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStep;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\ChosenPreferences;
use Tests\Support\Notifications\ScriptedReason;
use Tests\Support\Notifications\ScriptedSequenceReceivers;

/**
 * The four notices about a person's own payments that go on every channel (docs/design.md NTF-9, NTF-3,
 * NTF-4, PAY-20, PAY-23, MSG-6): a payment that failed, each notice of its recovery to the payer; a saved
 * card about to expire; a saved card that has expired; and a dispute. Each goes on every channel the person
 * has whatever they chose, and on the one they have where they have one; an address listed for a complaint
 * is not sent them, though it is still sent a security notice, and their other channels still are; one
 * sent outside a sequence, as an admin's reminder is, sends no text; a receipt still goes by the person's
 * choice alone; and a step of a case's sequence that names email alone goes on every channel too, checking
 * first that its reason still holds. The reason of each is answered by the test, so what is decided here is the
 * channels alone.
 */
final class PaymentNoticesEverywhereTest extends NotificationChoicesTestCase
{
    private ScriptedReason $reason;

    private ChosenPreferences $preferences;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reason = new ScriptedReason;
        $this->swap(ScriptedReason::class, $this->reason);
        $this->swap(RecoveryCaseStillOpen::class, $this->reason);
        $this->swap(CardExpiringReason::class, $this->reason);
        $this->swap(ScriptedSequenceReceivers::class, new ScriptedSequenceReceivers);
        $this->preferences = new ChosenPreferences;
        $this->swap(NotificationPreferences::class, $this->preferences);
    }

    /**
     * The notices of the four, by their keys.
     *
     * @return array<string, array{0: string}>
     */
    public static function paymentNotices(): array
    {
        return [
            'a payment that failed' => [RecoveryNotices::PAYMENT_FAILED],
            'a payment still due' => [RecoveryNotices::PAYMENT_PROBLEM],
            'the final notice before access ends' => [RecoveryNotices::FINAL_NOTICE],
            'a card about to expire' => [BillingNotices::CARD_EXPIRING],
            'a card that has expired' => [BillingNotices::CARD_EXPIRED],
            'a dispute' => [DisputeNotices::PAYMENT_DISPUTED],
        ];
    }

    #[DataProvider('paymentNotices')]
    public function test_a_person_who_chose_one_channel_is_sent_on_every_channel_they_have(string $key): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $chat);
        $this->preferences->channels[$key] = [Channel::ChatDirectMessage];

        $this->send($key, $person);

        $this->assertSame([['email', $this->emailOf($person)], ['chat', $account]], $this->carried());
    }

    #[DataProvider('paymentNotices')]
    public function test_a_person_with_one_channel_is_sent_on_it(string $key): void
    {
        $this->transport();
        $person = $this->knownPerson();

        $this->send($key, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }

    #[DataProvider('paymentNotices')]
    public function test_an_address_listed_for_a_complaint_is_not_sent_it_and_is_still_sent_a_security_notice(string $key): void
    {
        $this->transport();
        $person = $this->knownPerson();
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($this->emailOf($person), SuppressionReason::Complained, null)));

        $this->send($key, $person);
        $this->assertSame([], $this->carried(), 'A notice about payments does not go to an address listed for a complaint.');
        $this->listen($this->hook(HookName::SecondFactorReset, ['personId' => $person->public_id]));

        // A reset is told to every system admin as well, so the person's own notice is looked for among what was carried.
        $this->assertContains(['email', $this->emailOf($person)], $this->carried(), 'A security notice that goes everywhere still does.');
    }

    #[DataProvider('paymentNotices')]
    public function test_an_address_listed_for_a_complaint_is_left_out_and_the_person_s_other_channels_are_still_sent_it(string $key): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $chat);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($this->emailOf($person), SuppressionReason::Complained, null)));

        $this->send($key, $person);

        $this->assertSame([['chat', $account]], $this->carried());
    }

    public function test_a_notice_sent_outside_a_sequence_as_an_admin_s_reminder_is_goes_on_every_other_channel_and_sends_no_text(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $plugin);
        $this->consent($person, $this->phone($person));
        $this->preferences->channels[RecoveryNotices::PAYMENT_PROBLEM] = [Channel::Email];

        $this->send(RecoveryNotices::PAYMENT_PROBLEM, $person);

        $this->assertSame([['email', $this->emailOf($person)], ['chat', $account]], $this->carried());
    }

    public function test_a_receipt_still_goes_by_the_person_s_choice_alone(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $chat);
        $this->preferences->channels[LedgerNotices::PAYMENT_RECEIVED] = [Channel::ChatDirectMessage];

        $this->send(LedgerNotices::PAYMENT_RECEIVED, $person);

        $this->assertSame([['chat', $account]], $this->carried());
    }

    public function test_each_step_of_a_case_goes_on_every_channel_once_a_text_only_where_the_step_names_it_and_none_once_its_reason_ends(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $plugin);
        $this->consent($person, $this->phone($person));
        $this->preferences->channels[RecoveryNotices::PAYMENT_FAILED] = [Channel::Email];
        $this->preferences->channels[RecoveryNotices::PAYMENT_PROBLEM] = [Channel::Email];
        $subject = $this->ids->next();
        $sequence = new NotificationSequence('test.paymentFailedSteps', ScriptedSequenceReceivers::class, [
            new SequenceStep(0, RecoveryNotices::PAYMENT_FAILED, [Channel::Email]),
            new SequenceStep(3, RecoveryNotices::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage, Channel::Text]),
            new SequenceStep(7, RecoveryNotices::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage, Channel::Text]),
        ]);
        $this->app->make(NotificationSequences::class)->declare($sequence, SettingGroup::Communications);
        $this->settings->set($sequence->settingName(), $sequence->defaultSetting());
        $this->app->make(ScriptedSequenceReceivers::class)->people[$subject->value] = [$person];
        $this->start($sequence, $subject);

        $this->runSteps();
        $first = array_column($this->carried(), 0);
        $this->travel(3)->days();
        $this->runSteps();
        $this->runSteps();
        $second = array_slice(array_column($this->carried(), 0), 2);
        $this->reason->holds = false;
        $this->travel(4)->days();
        $this->runSteps();

        $this->assertSame(['email', 'chat'], $first, 'The step by email alone went on every channel but text.');
        $this->assertEqualsCanonicalizing(['email', 'chat', 'text'], $second, 'The step that names text went on every channel, once each.');
        $this->assertCount(5, $this->carried(), 'The step whose reason no longer held was not sent.');
        $this->assertContains(['chat', $account], $this->carried());
    }

    /**
     * Send one of the catalogue's notices to a person, filled with its made-up values, in a worker as the
     * system.
     *
     * @param  string  $key  The notice's key.
     * @param  Person  $person  The person.
     */
    private function send(string $key, Person $person): void
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);
        $this->asJob(function () use ($entry, $person): void {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), [...$entry->samples, 'name' => $person->display_name]), $this->ids->next()->value);
        });
    }

    /**
     * Start a sequence, in a transaction as the part that starts one does.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subject  The record it is about.
     */
    private function start(NotificationSequence $sequence, PublicId $subject): void
    {
        $sequences = $this->app->make(Sequences::class);
        $this->assertTrue(DB::transaction(static fn (): bool => $sequences->start($sequence->key, $subject)));
    }

    /**
     * Run the scheduled job that sends the steps due once, as the schedule runs it.
     */
    private function runSteps(): void
    {
        $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), function (): bool {
            $this->app->call([new SendDueSequenceSteps, 'handle']);

            return true;
        });
    }
}
