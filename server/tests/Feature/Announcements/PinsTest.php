<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\Capabilities\MessageDestination;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Jobs\Announcements\KeepPins;
use App\Models\Announcements\Announcement;
use App\Models\Announcements\AnnouncementPin;
use App\Models\Announcements\PinnedDestination;
use App\Services\Announcements\PinSync;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Announcements\PinRun;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeActorContext;
use Tests\Support\TableText;

/**
 * An announcement is kept in the pinned destinations it ticked from its start to its end (docs/design.md
 * MSG-12): posting takes the destinations a plugin lists with the most each holds; the job each minute works out
 * what each destination should hold, writes only when that changes and only after a read answers what the plugin
 * last answered, puts back what the destination held before at the last end and closes its holding; a write
 * whose answer was lost is kept, not written again; a person's change leaves the destination alone until every
 * announcement there has ended; a plugin that is off is waited for; and the read answers where each stands
 * at each destination. Each test keeps a place of its own at a plugin of its own, so the run's shared database
 * holds no other test's destination to it.
 */
final class PinsTest extends AnnouncementsTestCase
{
    public function test_a_place_is_written_at_the_start_once_for_each_change_appended_to_and_given_back_at_the_last_end(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $startsAt = $this->now()->addHour();
        $first = $this->posted($as, $plugin, $destination, ['startsAt' => $this->moment($startsAt), 'endsAt' => $this->moment($startsAt->addDays(2))]);

        $this->keepPins();
        $this->assertSame([0, 0], $this->calls($destination), 'Before the start nothing is called.');

        $this->travelTo($startsAt);
        $this->keepPins();
        $this->assertSame([1, 1], $this->calls($destination), 'At the start the destination is read once and written once.');
        $this->assertSame('Welcome | '.$this->short($first), $this->outbox->descriptions[$destination]);
        $holding = $this->holding($plugin, $destination);
        $this->assertSame(['Welcome', 'Welcome | '.$this->short($first)], [$holding?->held_before, $holding?->written_text]);
        $this->keepPins();
        $this->assertSame([1, 1], $this->calls($destination), 'A second run calls nothing.');

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$first, ['title' => 'Changed notice'], $as)->assertStatus(200);
        $this->keepPins();
        $this->keepPins();
        $this->assertSame('Welcome | '.$this->short($first), $this->outbox->descriptions[$destination]);
        $this->assertSame([2, 2], $this->calls($destination), 'An edit is written once, and a second run calls nothing.');

        $second = $this->posted($as, $plugin, $destination, ['endsAt' => $this->moment($startsAt->addDays(3))]);
        $this->keepPins();
        $this->assertSame('Welcome | '.$this->short($first).' | '.$this->short($second), $this->outbox->descriptions[$destination], 'A second announcement is appended.');

        $this->travelTo($startsAt->addDays(2));
        $this->keepPins();
        $this->assertSame('Welcome | '.$this->short($second), $this->outbox->descriptions[$destination], 'The first\'s end leaves the second.');

        $this->travelTo($startsAt->addDays(3));
        $this->keepPins();
        $this->assertSame('Welcome', $this->outbox->descriptions[$destination], 'The last end puts back what the destination held before.');
        $this->assertNull($this->holding($plugin, $destination), 'The holding is closed.');
        $calls = $this->calls($destination);
        $this->keepPins();
        $this->assertSame($calls, $this->calls($destination));
    }

    public function test_a_retire_takes_the_announcement_down_and_closes_the_holding(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$destination]);

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200);
        $this->keepPins();

        $this->assertSame('Welcome', $this->outbox->descriptions[$destination]);
        $this->assertNull($this->holding($plugin, $destination));
        $this->assertSame('takenDown', $this->pinRead($as, $id)['state']);
    }

    public function test_a_plugin_that_normalizes_the_text_is_never_taken_for_a_person(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $this->outbox->persistentNormalize = static fn (string $text): string => str_replace("\n", ' ', $text);
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->keepPins();
        $this->assertSame([1, 1], $this->calls($destination), 'Its second run calls nothing.');

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['body' => 'Open later tonight.'], $as)->assertStatus(200);
        $this->keepPins();

        $this->assertSame([2, 2], $this->calls($destination));
        $this->assertSame('Welcome | '.str_replace("\n", ' ', $this->short($id)), $this->outbox->descriptions[$destination]);
        $this->assertNull($this->holding($plugin, $destination)?->left_changed_at);
        $this->assertSame('shown', $this->pinRead($as, $id)['state']);
    }

    public function test_a_write_whose_answer_was_lost_at_the_opening_is_kept_and_not_written_again(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $holding = $this->holding($plugin, $destination);
        $this->assertNotNull($holding);
        // The run died after the write landed, before what it answered was kept.
        $this->rewrite($holding, ['written_text' => null, 'shown_text' => 'Welcome']);

        $this->keepPins();

        $this->assertSame([2, 1], $this->calls($destination), 'The next run reads and writes nothing.');
        $holding->refresh();
        $this->assertSame(['Welcome | '.$this->short($id), 'Welcome | '.$this->short($id)], [$holding->written_text, $holding->shown_text]);
        $this->assertNull($holding->left_changed_at, 'It is not taken for a person.');
        $this->keepPins();
        $this->assertSame([2, 1], $this->calls($destination));
    }

    public function test_a_write_whose_answer_was_lost_after_an_edit_is_kept_and_not_written_again(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $before = 'Welcome | '.$this->short($id);
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Changed notice'], $as)->assertStatus(200);
        $this->keepPins();
        $holding = $this->holding($plugin, $destination);
        $this->assertNotNull($holding);
        $this->rewrite($holding, ['written_text' => $before, 'shown_text' => $before]);

        $this->keepPins();

        $this->assertSame([3, 2], $this->calls($destination), 'The next run reads and writes nothing.');
        $holding->refresh();
        $this->assertSame('Welcome | '.$this->short($id), $holding->written_text);
        $this->assertNull($holding->left_changed_at);
        $this->assertSame('shown', $this->pinRead($as, $id)['state']);
    }

    public function test_a_place_a_person_changed_is_left_alone_until_every_announcement_there_has_ended(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $first = $this->posted($as, $plugin, $destination);
        $second = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->outbox->descriptions[$destination] = 'Pinned by a person';

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$first, ['title' => 'Changed notice'], $as)->assertStatus(200);
        $this->keepPins();
        $this->assertSame([2, 1], $this->calls($destination), 'The run that needs a write reads, and writes nothing.');
        $this->assertNotNull($this->holding($plugin, $destination)?->left_changed_at);
        $this->travelTo($this->now()->addMinute());
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$second, ['title' => 'Changed again'], $as)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$first, headers: $as)->assertStatus(200);
        $this->keepPins();
        $this->assertSame([2, 1], $this->calls($destination), 'Later edits and retires write nothing.');
        $this->assertNotNull($this->holding($plugin, $destination), 'The holding stays while one is current.');
        $this->assertTrue($this->pinRead($as, $first)['changedInBetween']);
        $this->assertTrue($this->pinRead($as, $second)['changedInBetween']);

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$second, headers: $as)->assertStatus(200);
        $this->keepPins();
        $this->assertNull($this->holding($plugin, $destination), 'It closes once none is current or scheduled.');
        $this->assertSame('Pinned by a person', $this->outbox->descriptions[$destination]);

        $third = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->assertSame('Pinned by a person', $this->holding($plugin, $destination)?->held_before, 'A new announcement starts from the person\'s text.');
        $this->assertSame('Pinned by a person | '.$this->short($third), $this->outbox->descriptions[$destination]);
        $this->assertFalse($this->pinRead($as, $third)['changedInBetween']);
    }

    public function test_a_plugin_off_at_the_start_is_waited_for_and_one_off_at_the_end_puts_the_text_back_once_on(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $startsAt = $this->now()->addHour();
        $id = $this->posted($as, $plugin, $destination, ['startsAt' => $this->moment($startsAt), 'endsAt' => $this->moment($startsAt->addDay())]);
        $this->switchTo($plugin, PluginState::Off);

        $this->travelTo($startsAt);
        $this->keepPins();
        $this->assertSame([0, 0], $this->calls($destination));
        $this->assertSame(['waiting', 'plugin'], [$this->pinRead($as, $id)['state'], $this->pinRead($as, $id)['waitingFor']]);
        $this->switchTo($plugin, PluginState::InUse);
        $this->keepPins();
        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$destination]);
        $this->assertSame('shown', $this->pinRead($as, $id)['state']);

        $this->switchTo($plugin, PluginState::Off);
        $this->travelTo($startsAt->addDay());
        $this->keepPins();
        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$destination], 'The text stays while the plugin is off.');
        $this->switchTo($plugin, PluginState::InUse);
        $this->keepPins();
        $this->assertSame('Welcome', $this->outbox->descriptions[$destination]);
        $this->assertNull($this->holding($plugin, $destination));
    }

    public function test_a_write_refused_for_good_fails_the_holding_and_nothing_more_is_written(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->outbox->descriptionMaxLength = 20;

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Changed notice'], $as)->assertStatus(200);
        $this->keepPins();
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Changed again'], $as)->assertStatus(200);
        $this->keepPins();

        $this->assertSame([2, 2], $this->calls($destination));
        $this->assertSame('The destination cannot be written.', $this->holding($plugin, $destination)?->failure_reason);
        $this->assertSame(['failed', 'The destination cannot be written.'], [$this->pinRead($as, $id)['state'], $this->pinRead($as, $id)['failureReason']]);
    }

    public function test_a_plugin_that_cannot_be_reached_changes_nothing_and_the_next_run_does_it(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->outbox->persistentRefusal = new Refusal(RefusalCode::Unavailable, 'Try again later.', 'The recording transport cannot be reached.');

        $this->keepPins();
        $this->assertNull($this->holding($plugin, $destination));
        $this->outbox->persistentRefusal = null;
        $this->keepPins();

        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$destination]);
    }

    public function test_an_announcement_that_ended_before_it_was_put_up_reads_taken_down_and_nothing_is_written(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200);

        $this->keepPins();

        $this->assertSame([0, 0], $this->calls($destination));
        $this->assertSame('takenDown', $this->pinRead($as, $id)['state']);
    }

    public function test_the_read_answers_where_it_stands_at_each_place(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board(str_repeat('x', 248));
        $roomy = $this->board('Welcome');
        $scheduled = $this->posted($as, $plugin, $roomy, ['startsAt' => $this->moment($this->now()->addDay())]);
        $noRoom = $this->posted($as, $plugin, $destination);
        $shown = $this->posted($as, $plugin, $roomy);
        $this->assertSame(['waiting', 'nextRun'], [$this->pinRead($as, $shown)['state'], $this->pinRead($as, $shown)['waitingFor']]);

        $this->keepPins();

        $this->assertSame(['waiting', 'start', null, false], array_values(array_intersect_key($this->pinRead($as, $scheduled), array_flip(['state', 'waitingFor', 'failureReason', 'changedInBetween']))));
        $this->assertSame(['waiting', 'room'], [$this->pinRead($as, $noRoom)['state'], $this->pinRead($as, $noRoom)['waitingFor']]);
        $this->assertSame(['pluginId' => $plugin->id->value, 'destination' => $roomy, 'name' => 'Name of '.$roomy, 'state' => 'shown', 'waitingFor' => null, 'failureReason' => null, 'changedInBetween' => false], $this->pinRead($as, $shown));
        $this->assertSame(str_repeat('x', 248), $this->outbox->descriptions[$destination], 'No room: nothing is written.');
    }

    public function test_a_post_is_refused_a_place_kept_nowhere_a_place_twice_and_more_than_the_bound(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $this->outbox->destinations[$plugin->name()] = [new MessageDestination('C0POSTONLY', 'posts-only', false)];
        $destination = $this->board();
        $before = (new Announcement)->newQuery()->count();

        $this->announce($as, ['pinnedDestinations' => [$this->persistentAt($plugin, 'C0POSTONLY')]])->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['pinnedDestinations.0.destination' => 'The plugin does not list this destination as one it keeps an announcement in.']);
        $this->announce($as, ['pinnedDestinations' => [$this->persistentAt($plugin, $destination), $this->persistentAt($plugin, $destination)]])->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['pinnedDestinations.1.destination' => 'This destination is chosen twice. Choose each destination once.']);
        $this->announce($as, ['pinnedDestinations' => array_map(fn (int $index): array => $this->persistentAt($plugin, $this->board()), range(0, 10))])->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument');

        $this->assertSame($before, (new Announcement)->newQuery()->count());
    }

    public function test_a_post_whose_plugin_cannot_list_its_places_makes_nothing(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board();
        $this->outbox->destinationsThrow = true;
        $ticks = (new AnnouncementPin)->newQuery()->count();

        $this->announce($as, ['pinnedDestinations' => [$this->persistentAt($plugin, $destination)]])->assertJsonPath('error.code', 'unavailable');

        $this->assertSame($ticks, (new AnnouncementPin)->newQuery()->count());
    }

    public function test_the_places_are_left_out_of_the_answer_for_a_caller_who_does_not_read_every_broadcast(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        [, $member] = $this->signedIn();
        $plugin = $this->keeper();
        $id = $this->posted($as, $plugin, $this->board());

        $read = $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $member)->assertStatus(200);

        $this->assertArrayNotHasKey('pinnedDestinations', (array) $read->json());
        $this->assertCount(1, (array) $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $as)->json('pinnedDestinations'));
    }

    public function test_the_job_is_scheduled_each_minute_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(KeepPins::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === KeepPins::key()));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events[0]->expression);
    }

    public function test_the_texts_of_a_place_reach_no_audit_entry_and_no_answer(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        [, $auditor] = $this->signedIn([Permission::SystemAuditEntryView]);
        $plugin = $this->keeper();
        $before = 'Board text '.$this->unknownId()->value;
        $destination = $this->board($before);
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $holding = $this->holding($plugin, $destination);
        $this->assertNotNull($holding);
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200);
        $this->keepPins();
        $this->assertSame($before, $this->outbox->descriptions[$destination], 'Opened, written and put back.');

        $entries = DB::table('audit_entries')->where('record_public_id', $holding->public_id)->get()->all();
        $this->assertNotEmpty($entries);
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $before), 'No audit entry holds the text.');
        $written = [];
        foreach ($entries as $entry) {
            foreach ((array) json_decode((string) $entry->changes, true, flags: JSON_THROW_ON_ERROR) as $change) {
                if (is_array($change) && in_array($change['field'] ?? null, ['heldBefore', 'writtenText', 'shownText', 'pendingText'], true)) {
                    $written[] = $change;
                }
            }
        }
        $this->assertNotEmpty($written, 'An entry still says that the texts changed.');
        foreach ($written as $change) {
            $this->assertSame('secret', $change['auditClass']);
            $this->assertArrayNotHasKey('before', $change);
            $this->assertArrayNotHasKey('after', $change);
        }
        $answers = [
            $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200),
            $this->callOperation('GET', '/api/v1/announcements', headers: $as)->assertStatus(200),
            $this->callOperation('GET', '/api/v1/auditEntries?recordType='.$entries[0]->record_type.'&recordId='.$holding->public_id, headers: $auditor)->assertStatus(200),
        ];
        foreach ($answers as $response) {
            $this->assertStringNotContainsString($before, (string) $response->getContent());
        }
    }

    public function test_a_write_whose_answer_was_lost_is_taken_for_its_own_after_the_text_changed(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'First change'], $as)->assertStatus(200);
        $this->outbox->persistentWriteLost = new Refusal(RefusalCode::Unavailable, 'Try again later.', 'The answer of the write was lost.');
        $this->keepPins();
        $this->outbox->persistentWriteLost = null;
        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$destination], 'The write landed.');

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Second change'], $as)->assertStatus(200);
        $this->keepPins();

        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$destination], 'The new text is written.');
        $this->assertSame([3, 3], $this->calls($destination));
        $this->assertNull($this->holding($plugin, $destination)?->left_changed_at, 'Its own write is not taken for a person.');
        $this->assertSame(['shown', false], [$this->pinRead($as, $id)['state'], $this->pinRead($as, $id)['changedInBetween']]);
    }

    public function test_a_retire_after_a_write_whose_answer_was_lost_puts_back_what_the_place_held(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'First change'], $as)->assertStatus(200);
        $this->outbox->persistentWriteLost = new Refusal(RefusalCode::Unavailable, 'Try again later.', 'The answer of the write was lost.');
        $this->keepPins();
        $this->outbox->persistentWriteLost = null;

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200);
        $this->keepPins();

        $this->assertSame('Welcome', $this->outbox->descriptions[$destination]);
        $this->assertNull($this->holding($plugin, $destination), 'The holding is closed.');
        $this->assertSame(['takenDown', false], [$this->pinRead($as, $id)['state'], $this->pinRead($as, $id)['changedInBetween']]);
    }

    public function test_a_place_its_plugin_no_longer_lists_opens_its_holding_failed(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        unset($this->outbox->descriptions[$destination]);

        $this->keepPins();

        $this->assertSame([0, 0], $this->calls($destination), 'Nothing is read or written.');
        $this->assertSame(PinSync::NOT_LISTED, $this->holding($plugin, $destination)?->failure_reason);
        $this->assertSame(['failed', PinSync::NOT_LISTED], [$this->pinRead($as, $id)['state'], $this->pinRead($as, $id)['failureReason']]);
    }

    public function test_a_read_refused_for_good_at_the_opening_opens_its_holding_failed(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $id = $this->posted($as, $plugin, $destination);
        $this->outbox->persistentRefusal = new Refusal(RefusalCode::ChannelUnsupported, 'The channel is archived.', 'The recording transport refuses the destination.');

        $this->keepPins();
        $this->outbox->persistentRefusal = null;
        $this->keepPins();

        $this->assertSame([1, 0], $this->calls($destination), 'Read once, never written, and not tried again.');
        $this->assertSame('The channel is archived.', $this->holding($plugin, $destination)?->failure_reason);
        $this->assertSame('failed', $this->pinRead($as, $id)['state']);
    }

    public function test_a_failed_holding_stays_open_while_an_announcement_there_is_only_scheduled(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $first = $this->posted($as, $plugin, $destination);
        $this->outbox->persistentRefusal = new Refusal(RefusalCode::ChannelUnsupported, 'The channel is archived.', 'The recording transport refuses the destination.');
        $this->keepPins();
        $this->outbox->persistentRefusal = null;
        $failed = $this->holding($plugin, $destination);
        $this->assertNotNull($failed?->failed_at);
        $later = $this->posted($as, $plugin, $destination, ['startsAt' => $this->moment($this->now()->addDay())]);
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$first, headers: $as)->assertStatus(200);

        $this->keepPins();
        $this->assertSame($failed->id, $this->holding($plugin, $destination)?->id, 'It stays open while one is scheduled.');

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$later, headers: $as)->assertStatus(200);
        $this->keepPins();
        $this->assertNull($this->holding($plugin, $destination), 'It closes once none is current or scheduled.');
        $this->assertSame([1, 0], $this->calls($destination));
    }

    public function test_a_failed_holding_closes_and_a_new_announcement_opens_a_fresh_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $first = $this->posted($as, $plugin, $destination);
        $this->outbox->persistentRefusal = new Refusal(RefusalCode::ChannelUnsupported, 'The channel is archived.', 'The recording transport refuses the destination.');
        $this->keepPins();
        $this->outbox->persistentRefusal = null;
        $failed = $this->holding($plugin, $destination);
        $this->assertNotNull($failed?->failed_at);
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$first, headers: $as)->assertStatus(200);
        $this->keepPins();
        $this->assertNotNull($failed->refresh()->ended_at, 'The failed holding closes.');

        $second = $this->posted($as, $plugin, $destination);
        $this->keepPins();

        $fresh = $this->holding($plugin, $destination);
        $this->assertNotNull($fresh);
        $this->assertNotSame($failed->id, $fresh->id);
        $this->assertNull($fresh->failed_at);
        $this->assertSame('Welcome | '.$this->short($second), $this->outbox->descriptions[$destination]);
        $this->assertSame('shown', $this->pinRead($as, $second)['state']);
    }

    public function test_a_place_that_cannot_be_kept_stops_no_other(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $suffix = strtoupper(bin2hex(random_bytes(6)));
        [$broken, $kept] = ['PA'.$suffix, 'PB'.$suffix];
        $this->outbox->descriptions[$broken] = 'Welcome';
        $this->outbox->descriptions[$kept] = 'Welcome';
        $this->posted($as, $plugin, $broken);
        $id = $this->posted($as, $plugin, $kept);
        $this->keepPins();
        $holding = $this->holding($plugin, $broken);
        $this->assertNotNull($holding);
        // A holding no run could have left: every step at its destination throws.
        $this->rewrite($holding, ['held_before' => null]);
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Changed notice'], $as)->assertStatus(200);

        $this->keepPins();

        $this->assertSame('Welcome | '.$this->short($id), $this->outbox->descriptions[$kept], 'The destination after it is kept.');
        $this->assertSame([[1, 1], [2, 2]], [$this->calls($broken), $this->calls($kept)]);
        $this->rewrite($holding, ['held_before' => 'Welcome']);
    }

    public function test_a_run_with_nothing_to_call_reads_no_plugin(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $this->keepPins();
        $nothing = $this->statementsOf(fn (): PinRun => $this->keepPins());
        $destination = $this->board('Welcome');
        $this->posted($as, $plugin, $destination);
        $this->keepPins();

        $idle = $this->statementsOf(fn (): PinRun => $this->keepPins());

        $this->assertSame([], array_values(array_filter([...$nothing, ...$idle], static fn (string $sql): bool => str_contains($sql, '"plugins"'))), 'No plugin is read.');
        $this->assertSame([1, 1], $this->calls($destination));
    }

    public function test_a_page_of_announcements_reads_their_places_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $this->posted($as, $plugin, $destination);
        $this->keepPins();
        $list = fn (): TestResponse => $this->callOperation('GET', '/api/v1/announcements?status=current', headers: $as)->assertStatus(200);
        $one = $this->statementsOf($list);
        $other = $this->board('Notices');
        foreach ([$destination, $other, $other] as $where) {
            $this->posted($as, $plugin, $where);
        }
        $this->keepPins();

        $four = $this->statementsOf($list);

        $this->assertCount(count($one), $four);
        $this->assertGreaterThanOrEqual(4, count((array) $list()->json('items')));
    }

    public function test_a_post_sent_again_lists_no_place_and_writes_no_second_tick(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $destination = $this->board('Welcome');
        $key = 'announcement-'.$this->unknownId()->value;
        $body = ['title' => 'Notice '.$this->unknownId()->value, 'pinnedDestinations' => [$this->persistentAt($plugin, $destination)]];
        $id = (string) $this->announce($as, $body, $key)->assertStatus(201)->json('id');
        $asked = $this->outbox->destinationsAsked;

        $this->announce($as, $body, $key)->assertStatus(201)->assertJsonPath('id', $id);

        $this->assertSame($asked, $this->outbox->destinationsAsked, 'No destination is listed again.');
        $this->assertSame(1, (new AnnouncementPin)->newQuery()->where('announcement_id', $this->announcement($id)->id)->count());
    }

    /**
     * Post an announcement kept in one pinned destination, and answer its id.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  InstalledPlugin  $plugin  The plugin that keeps the destination.
     * @param  string  $destination  The destination.
     * @param  array<string, mixed>  $body  More of the announcement.
     */
    private function posted(array $as, InstalledPlugin $plugin, string $destination, array $body = []): string
    {
        return (string) $this->announce($as, ['pinnedDestinations' => [$this->persistentAt($plugin, $destination)], ...$body])->assertStatus(201)->json('id');
    }

    /**
     * An announcement's title and body as a destination shows them.
     *
     * @param  string  $id  The announcement's id.
     */
    private function short(string $id): string
    {
        $announcement = $this->announcement($id);

        return $announcement->title."\n\n".$announcement->body;
    }

    /**
     * How many times a destination was read, and written.
     *
     * @param  string  $destination  The destination.
     * @return array{0: int, 1: int}
     */
    private function calls(string $destination): array
    {
        return [
            count(array_filter($this->outbox->descriptionReads, static fn (string $read): bool => $read === $destination)),
            count(array_filter($this->outbox->descriptionWrites, static fn (array $write): bool => $write['destination'] === $destination)),
        ];
    }

    /**
     * The open holding of a destination; null for none.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $destination  The destination.
     */
    private function holding(InstalledPlugin $plugin, string $destination): ?PinnedDestination
    {
        return (new PinnedDestination)->newQuery()->where('plugin_id', $plugin->recordId)->where('destination', $destination)->whereNull('ended_at')->first();
    }

    /**
     * Write some columns of a holding as a run that died would have left them.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  array<string, ?string>  $columns  The columns.
     */
    private function rewrite(PinnedDestination $holding, array $columns): void
    {
        $this->actors->actingAs(FakeActorContext::job('test:runDied'), static fn (): bool => DB::transaction(static fn (): bool => $holding->fill($columns)->save()));
    }

    /**
     * The one pinned destination of an announcement, as its read answers it to the caller.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $id  The announcement's id.
     * @return array<string, mixed>
     */
    private function pinRead(array $as, string $id): array
    {
        $destinations = (array) $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200)->json('pinnedDestinations');
        $this->assertCount(1, $destinations);

        return (array) $destinations[0];
    }

    /**
     * Switch a plugin on or off, as an admin does.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  On or off.
     */
    private function switchTo(InstalledPlugin $plugin, PluginState $state): void
    {
        $registry = $this->app->make(PluginRegistry::class);
        $installed = null;
        foreach ($registry->installed() as $one) {
            $installed = $one->recordId === $plugin->recordId ? $one : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $switched = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($installed, $state)));
        $this->assertInstanceOf(InstalledPlugin::class, $switched);
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * The statements some work makes, in order, with the plugins read afresh.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @return list<string>
     */
    private function statementsOf(\Closure $work): array
    {
        // A registry made afresh, so a plugin read is a statement here and not one made earlier.
        $this->app->forgetInstance(PluginRegistry::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $statements = array_map(static fn (array $query): string => (string) $query['query'], DB::getQueryLog());
        DB::disableQueryLog();

        return $statements;
    }
}
