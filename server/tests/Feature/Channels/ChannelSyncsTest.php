<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Channels\AutomaticChannelProblem;
use App\Enums\Integrations\PluginState;
use App\Jobs\Channels\SendChannelNotice;
use App\Jobs\Channels\SyncAutomaticChannels;
use App\Models\People\Person;
use App\Services\Channels\ChannelSyncMarks;
use App\Services\Integrations\PluginAdministration;
use App\Support\Channels\ChannelNotices;
use App\Support\Channels\ChannelSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * An automatic channel kept to its set of people (docs/design.md SLK-4, D96, SLK-9, SLK-11, INT-15): a
 * person who qualifies is added once; one who left by choice is not put back until they stop qualifying
 * and qualify again; one who no longer qualifies is removed and told, whoever was there before; an
 * account tied to nobody, the app's own among them, is left alone; a change the chat service does not
 * allow tells the membership role once; a run removes at most the setting's number; a transport that
 * cannot be asked changes nothing and the next run completes it; and a transport with automatic channels
 * is not switched off.
 */
final class ChannelSyncsTest extends ChannelsTestCase
{
    public function test_a_qualifying_person_not_in_the_channel_is_added_in_one_call_and_once(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $absent = $this->people->person();
        $present = $this->people->person();
        $this->give($absent, $role);
        $this->give($present, $role);
        $absentAccount = $this->tieChat($absent, $chat);
        $presentAccount = $this->tieChat($present, $chat);
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $presentAccount]);
        $channel = $this->automatic($chat, $place, $role);

        $this->assertTrue($this->syncOnce($channel));
        $this->assertTrue($this->syncOnce($channel));

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $absentAccount, $presentAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($place));
        $this->assertSame(1, $this->kept->additionCalls, 'One call adds the absent, and a second run adds nobody.');
        $this->assertSame(0, $this->kept->removals);
        $this->assertNull($this->app->make(ChannelSyncMarks::class)->of([$channel->id])[$channel->id]->problem);
    }

    public function test_a_person_who_left_by_choice_stays_out_until_they_stop_qualifying_and_qualify_again(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $person = $this->people->person();
        $grant = $this->give($person, $role);
        $account = $this->tieChat($person, $chat);
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $account]);
        $channel = $this->automatic($chat, $place, $role);
        $this->syncOnce($channel);

        $this->fake->places[$place]['members'] = [FakeMessageTransportPlugin::OWN_ACCOUNT];
        $this->syncOnce($channel);
        $this->assertSame([FakeMessageTransportPlugin::OWN_ACCOUNT], $this->membersOf($place), 'A person who left is not put back.');

        $this->end($grant);
        $this->syncOnce($channel);
        $this->give($person, $role);
        $this->syncOnce($channel);
        $this->assertContains($account, $this->membersOf($place), 'Qualifying again puts them back.');
        $this->assertSame(0, $this->kept->removals, 'Nobody absent is removed.');
    }

    public function test_a_person_who_no_longer_qualifies_is_removed_and_told_by_a_notice_they_cannot_turn_off(): void
    {
        $this->transport();
        $chat = $this->keeper();
        $role = $this->role();
        $person = $this->knownPerson();
        $grant = $this->give($person, $role);
        $account = $this->tieChat($person, $chat);
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $account]);
        $channel = $this->automatic($chat, $place, $role);
        $this->syncOnce($channel);

        $this->end($grant);
        $this->syncOnce($channel);
        $this->syncOnce($channel);

        $this->assertSame([FakeMessageTransportPlugin::OWN_ACCOUNT], $this->membersOf($place));
        $this->assertSame(1, $this->kept->removals);
        $jobs = $this->workNotices();
        $this->assertSame([ChannelNotices::REMOVED], array_map(static fn (SendChannelNotice $job): string => $job->key, $jobs));
        $told = $this->outbox->to($this->emailOf($person));
        $this->assertCount(1, $told);
        $this->assertStringContainsString('You are no longer in '.$channel->name.', which is for the holders of the role '.$role->name.'.', $told[0]->text);
        $this->assertFalse($this->app->make(NotificationCatalogue::class)->find(ChannelNotices::REMOVED)?->canBeTurnedOff);
        foreach ($this->fake->carried as $carried) {
            $this->assertNull($carried['message']->to->place, 'Nothing is posted in a channel.');
        }
        $this->workNotices();
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)), 'A job worked again tells nobody twice.');
    }

    public function test_someone_there_before_is_removed_and_an_account_tied_to_nobody_and_the_app_s_own_are_left_alone(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $before = $this->people->person();
        $beforeAccount = $this->tieChat($before, $chat);
        $stranger = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $stranger, $beforeAccount]);
        $channel = $this->automatic($chat, $place, $role);

        $this->syncOnce($channel);

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $stranger];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($place));
    }

    public function test_a_removal_and_an_addition_the_chat_service_does_not_allow_tell_the_membership_role_once_each(): void
    {
        $this->transport();
        $admin = $this->membershipAdmin();
        $chat = $this->keeper();
        $role = $this->role();
        $kept = $this->people->person(name: 'Sample Kept In');
        $keptAccount = $this->tieChat($kept, $chat);
        $out = $this->people->person(name: 'Sample Kept Out');
        $this->give($out, $role);
        $outAccount = $this->tieChat($out, $chat);
        $this->fake->notAllowed = [$keptAccount, $outAccount];
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $keptAccount]);
        $channel = $this->automatic($chat, $place, $role);

        $this->syncOnce($channel);
        $this->syncOnce($channel);

        $jobs = $this->workNotices();
        $keys = array_map(static fn (SendChannelNotice $job): string => $job->key, $jobs);
        sort($keys);
        $this->assertSame([ChannelNotices::NOT_ADDED, ChannelNotices::NOT_REMOVED], $keys, 'Each is told once however many runs meet it.');
        $texts = array_map(static fn (OutgoingMessage $message): string => $message->text, $this->outbox->to($this->emailOf($admin)));
        sort($texts);
        $this->assertSame([
            $chat->name().' did not allow Sample Kept In to be removed from '.$channel->name.'. Remove them by hand.',
            $chat->name().' did not allow Sample Kept Out to be added to '.$channel->name.'. Add them by hand.',
        ], $texts, 'With no frontend address set, the notice carries no link.');
        $this->assertSame([], $this->outbox->to($this->emailOf($kept)), 'Nobody but the role hears of a removal refused.');

        $this->fake->notAllowed = [];
        $this->syncOnce($channel);
        $this->assertContains($outAccount, $this->membersOf($place), 'Once allowed, the next run makes the change.');
        $this->assertNotContains($keptAccount, $this->membersOf($place), 'Once allowed, the next run makes the change.');
    }

    public function test_a_merge_moves_what_a_channel_s_runs_kept_of_the_person_merged_to_the_person_kept(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $merged = $this->people->person();
        $account = $this->tieChat($merged, $chat);
        $this->fake->notAllowed = [$account];
        $channel = $this->automatic($chat, $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $account]), $role);
        $this->syncOnce($channel);
        $kept = $this->people->person();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('automatic_channel_refusals')->where('person_id', $merged->id)->count());
        $this->assertSame(1, DB::table('automatic_channel_refusals')->where('automatic_channel_id', $channel->id)->where('person_id', $kept->id)->count());
    }

    public function test_a_run_removes_at_most_the_setting_s_number_and_says_the_rest_wait_for_the_next(): void
    {
        $this->settings->set(ChannelSettings::REMOVALS_PER_RUN, 2);
        $chat = $this->keeper();
        $role = $this->role();
        $accounts = [];
        for ($n = 0; $n < 3; $n++) {
            $accounts[] = $this->tieChat($this->people->person(), $chat);
        }
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, ...$accounts]);
        $channel = $this->automatic($chat, $place, $role);
        $marks = $this->app->make(ChannelSyncMarks::class);

        $this->syncOnce($channel);
        $this->assertSame(2, $this->kept->removals);
        $this->assertCount(2, $this->membersOf($place));
        $this->assertSame(AutomaticChannelProblem::RemovalsLeftOver, $marks->of([$channel->id])[$channel->id]->problem);

        $this->syncOnce($channel);
        $this->assertSame(3, $this->kept->removals);
        $this->assertSame([FakeMessageTransportPlugin::OWN_ACCOUNT], $this->membersOf($place));
        $this->assertNull($marks->of([$channel->id])[$channel->id]->problem);
    }

    public function test_a_transport_that_cannot_be_asked_changes_nothing_and_the_next_run_completes_it(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $person = $this->people->person();
        $this->give($person, $role);
        $account = $this->tieChat($person, $chat);
        $place = $this->place();
        $channel = $this->automatic($chat, $place, $role);
        $marks = $this->app->make(ChannelSyncMarks::class);
        $this->fake->down = true;

        $this->assertTrue($this->syncOnce($channel));
        $this->assertSame([FakeMessageTransportPlugin::OWN_ACCOUNT], $this->membersOf($place));
        $this->assertSame(AutomaticChannelProblem::Unavailable, $marks->of([$channel->id])[$channel->id]->problem);

        $this->fake->down = false;
        $this->syncOnce($channel);
        $this->assertContains($account, $this->membersOf($place));
        $this->assertNull($marks->of([$channel->id])[$channel->id]->problem);
    }

    public function test_a_channel_the_chat_service_cannot_read_is_said_and_changes_nothing(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $place = $this->place();
        $channel = $this->automatic($chat, $place, $role);
        unset($this->fake->places[$place]);

        $this->syncOnce($channel);

        $this->assertSame(AutomaticChannelProblem::ChannelUnreadable, $this->app->make(ChannelSyncMarks::class)->of([$channel->id])[$channel->id]->problem);
        $this->assertSame(0, $this->kept->removals + $this->kept->additionCalls);
    }

    public function test_a_transport_with_an_automatic_channel_goes_on_keeping_it_while_wound_down_and_is_not_switched_off(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $person = $this->people->person();
        $this->give($person, $role);
        $account = $this->tieChat($person, $chat);
        $place = $this->place();
        $channel = $this->automatic($chat, $place, $role);
        $administration = $this->app->make(PluginAdministration::class);
        $closing = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($chat, PluginState::Closing)));
        $this->assertInstanceOf(InstalledPlugin::class, $closing);

        $this->syncOnce($channel);
        $this->assertContains($account, $this->membersOf($place), 'A transport being wound down still keeps its channels.');

        $off = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($closing, PluginState::Off)));
        $this->assertInstanceOf(Refusal::class, $off);
        $this->assertSame(RefusalCode::StillDependedOn, $off->code);
        $this->assertStringContainsString('automatic channels', $off->message);
    }

    public function test_the_job_is_scheduled_every_ten_minutes_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(SyncAutomaticChannels::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === SyncAutomaticChannels::key()));
        $this->assertCount(1, $events);
        $this->assertSame('*/10 * * * *', $events[0]->expression);
    }
}
