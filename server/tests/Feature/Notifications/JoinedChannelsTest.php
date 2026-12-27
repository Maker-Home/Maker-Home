<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Recovery\RecoveryNotices;
use App\Support\MailingLists\MailingListNotices;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStepChannels;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Where the one decider of channels meets the parts that send through it: a person's choice of email alone holds for
 * no step of recovery's sequences, each a notice of the Billing group, and a message to an address that is no person's
 * goes by email only (NTF-3, NTF-6, NTF-9, PAY-23, MSG-3).
 */
final class JoinedChannelsTest extends NotificationsTestCase
{
    public function test_a_person_who_chose_email_alone_gets_every_step_of_recovery_on_every_channel(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat']);
        $person = $this->knownPerson();
        $this->tieChat($person, $plugin);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        $choice = $this->app->make(ChannelChoice::class);
        $steps = $this->app->make(SequenceStepChannels::class);
        $target = new NotificationTarget(Recipient::person($person), []);
        $chosen = [];
        $reached = [];

        foreach (RecoveryNotices::sequences() as $sequence) {
            foreach ($sequence->defaultSteps as $number => $step) {
                $entry = $catalogue->find($step->notificationKey);
                $this->assertInstanceOf(NotificationEntry::class, $entry);
                if (! isset($chosen[$entry->key])) {
                    $this->choose($person, $entry, [Channel::Email]);
                    $chosen[$entry->key] = true;
                }
                $origin = "test.{$sequence->key}.{$number}";
                [$together, $order] = $steps->during($origin, $step->channels, static fn (): array => [$choice->sentTogether($entry, $target, $origin), $choice->allowed($entry, $target, $origin)]);
                $reached["{$sequence->key} {$number}"] = [$together, $order[0] ?? null, $entry->everywhere];
            }
        }

        $this->assertNotSame([], $reached);
        foreach ($reached as $step => [$together, $first, $everywhere]) {
            $this->assertTrue($everywhere, "The step {$step} is a notice of the Billing group.");
            $this->assertSame([Channel::Email, Channel::ChatDirectMessage], $together, "The step {$step} goes on every channel the person has.");
            $this->assertSame(Channel::Email, $first, "The step {$step} is tried by email first.");
        }
    }

    public function test_a_message_to_an_address_alone_goes_by_email_only_and_falls_back_nowhere(): void
    {
        $this->transport(['carriesEmail', 'carriesChat']);
        $entry = $this->app->make(NotificationCatalogue::class)->find(MailingListNotices::CONFIRM_SUBSCRIPTION);
        $this->assertInstanceOf(NotificationEntry::class, $entry);
        $choice = $this->app->make(ChannelChoice::class);
        $target = new NotificationTarget(Recipient::address('alone-'.$this->ids->next()->value.'@example.org'), []);

        $this->assertSame([Channel::Email], $choice->allowed($entry, $target));
        $this->assertSame([Channel::Email], $choice->sentTogether($entry, $target));
        $origin = 'test.addressAlone.'.$this->ids->next()->value;
        $inChat = $this->app->make(SequenceStepChannels::class)->during($origin, [Channel::ChatDirectMessage], static fn (): array => [$choice->allowed($entry, $target, $origin), $choice->sentTogether($entry, $target, $origin)]);
        $this->assertSame([[], []], $inChat, 'Where email is not to be used, nothing else is.');
    }

    /**
     * Record what a person chose for a notification, through the one writer of choices, as they would.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Channel>  $channels  What they chose, in their order.
     */
    private function choose(Person $person, NotificationEntry $entry, array $channels): void
    {
        $book = $this->app->make(NotificationPreferenceRepository::class);
        $choice = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $book->change($person, $entry, $channels)));
        $this->assertNotInstanceOf(Refusal::class, $choice);
    }
}
