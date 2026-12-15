<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\PluginState;
use App\Enums\SessionListings\SessionListingDue;
use App\Enums\SessionListings\SessionListingStatus;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\RecurrenceFrequency;
use App\Enums\Sessions\SessionRegistration;
use App\Jobs\SessionListings\PostSessionListing;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Services\Integrations\PluginRegistry;
use App\Services\SessionListings\SessionListingDestinations;
use App\Services\SessionListings\SessionListingRepository;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepeats;
use App\Services\Sessions\SessionRepository;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Programs\ProgramChange;
use App\Support\SessionListings\ListingNotPostedYet;
use App\Support\SessionListings\SessionListingDestination;
use App\Support\SessionListings\SessionListingView;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * Each published session is posted to every destination (docs/design.md EVT-13, EVT-38, EVT-15, SLK-5, QUE-3,
 * INT-11, INT-15, P8): once to a publisher and once to a transport's destinations; nowhere for a draft or
 * a private session; to the destinations in use when it was published and no others; a run of repeats as one
 * listing; once though a job runs twice; changed only where what it says changed; canceled when it is; a
 * destination that is down tried again, one that takes it only by hand waiting in the task list, and a throw holding
 * nothing back; a plugin that is off asked nothing; a session for members in the short form, and nothing of a person in any listing; and a plugin
 * held on a developer's machine no destination.
 *
 * Repeating a session 52 times and working each repeat's jobs takes seconds, so that test is in the group
 * `slow`.
 */
final class SessionListingRunTest extends SessionListingsTestCase
{
    public function test_a_published_event_is_posted_once_to_a_publisher_and_once_to_a_transports_place(): void
    {
        $publisher = $this->publisher();
        [$transport, $destination] = $this->transport();
        $session = $this->event();

        $this->announce(HookName::SessionPublished, $session);
        $this->assertSame(2, $this->work([$session]));
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'));
        $posted = $this->listing($session, $publisher);
        $this->assertStringStartsWith('scripted-'.$posted->public_id.'.1.post.', (string) $posted->external_reference, 'The key is the listing, its round, the call and the digest.');
        $this->assertNotNull($posted->posted_digest);
        $carried = $this->outbox->to($destination);
        $this->assertCount(1, $carried, 'One post to the destination.');
        $this->assertStringStartsWith('Intro to soldering, ', (string) $carried[0]->text);
        $this->assertStringEndsWith(self::FRONTEND.'/sessions/'.$session->public_id, (string) $carried[0]->text);
        $this->assertNull($this->listing($session, $transport)->url);
        $this->assertNotNull($this->listing($session, $transport)->posted_at);
    }

    public function test_a_draft_and_a_private_event_are_posted_nowhere(): void
    {
        $publisher = $this->publisher();
        $draft = $this->event(publish: false);
        $private = $this->event('A private booking', ['private' => true, 'registration' => SessionRegistration::None], publish: false);

        $this->announce(HookName::SessionPublished, $draft);
        $this->announce(HookName::SessionPublished, $private);
        $this->announce(HookName::SessionChanged, $draft);

        $this->assertSame(0, $this->stored(SessionListing::class)->whereIn('session_id', [$draft->id, $private->id])->count());
        $this->assertSame([], $this->calls($publisher));
    }

    public function test_a_place_taken_into_use_after_the_event_was_published_is_no_place_of_it(): void
    {
        $first = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $later = $this->publisher();

        $this->changeProgram($session, new ProgramChange('Intro to soldering, moved', null, null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['title']);
        $this->work([$session]);

        $this->assertSame(1, $this->callsOf($first, 'change'));
        $this->assertSame([], $this->calls($later));
        $this->assertSame(1, $this->stored(SessionListing::class)->where('session_id', $session->id)->count());
    }

    #[Group('slow')]
    public function test_a_run_of_52_repeats_is_posted_once_and_a_change_to_one_repeat_changes_the_runs_listing(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $repeats = $this->app->make(SessionRepeats::class)->repeat($session, RecurrenceFrequency::Weekly, 1, [], [], 53, null, allowDoubleBooking: true);
        $this->assertIsArray($repeats);
        $this->assertCount(52, $repeats);
        foreach ($repeats as $repeat) {
            $this->announce(HookName::SessionPublished, $repeat);
        }
        $this->work([$session]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'), 'The run is posted once.');
        $this->assertSame(1, $this->callsOf($publisher, 'change'), 'Its dates are added once.');
        $this->assertSame(1, $this->stored(SessionListing::class)->whereIn('session_id', [$session->id, ...array_map(static fn (Session $repeat): int => $repeat->id, $repeats)])->count());
        $this->assertCount(53, $this->lastListing($publisher)->dates, 'The listing names each date of the run.');

        $this->app->make(SessionRepository::class)->cancel($repeats[10], 'The room is booked.');
        $this->announce(HookName::SessionCanceled, $repeats[10]);
        $this->work([$session]);

        $this->assertSame(2, $this->callsOf($publisher, 'change'), 'A canceled repeat changes the run\'s listing.');
        $this->assertSame(0, $this->callsOf($publisher, 'cancel'));
        $this->assertCount(52, $this->lastListing($publisher)->dates);
    }

    public function test_a_job_run_twice_posts_once(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $listing = $this->listing($session, $publisher);

        $this->runJob($listing);
        $this->runJob($listing);

        $this->assertSame(1, $this->callsOf($publisher, 'post'));
    }

    public function test_a_listing_carries_the_description_as_plain_text(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->changeProgram($session, new ProgramChange(null, "## Soldering\n\nLearn to **solder** a [kit](https://example.org/kit).\n\n- Take it home.", null, false, null, false, null, null));
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $this->assertSame("Soldering\nLearn to solder a kit.\nTake it home.", $this->lastListing($publisher)->text);
    }

    public function test_a_change_is_posted_only_where_what_the_listing_says_changed(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $this->changeProgram($session, new ProgramChange(null, null, null, false, null, true, 12, null));
        $this->announce(HookName::SessionChanged, $session, ['seats']);
        $this->work([$session]);
        $this->assertSame(0, $this->callsOf($publisher, 'change'), 'The seats are not in the listing.');

        $this->changeProgram($session, new ProgramChange(null, 'Learn to solder a kit, and take it home.', null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['description']);
        $this->work([$session]);

        $this->assertSame(1, $this->callsOf($publisher, 'change'));
        $this->assertSame('Learn to solder a kit, and take it home.', $this->lastListing($publisher)->text);
        $this->assertSame(SessionListingStatus::Posted, $this->viewAt($session, $publisher)->status);
    }

    public function test_a_canceled_event_cancels_its_listing(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $this->app->make(SessionRepository::class)->cancel($session, 'The teacher is ill.');
        $this->announce(HookName::SessionCanceled, $session);
        $this->work([$session]);
        $this->announce(HookName::SessionCanceled, $session);
        $this->work([$session]);

        $this->assertSame(1, $this->callsOf($publisher, 'cancel'));
        $this->assertNotNull($this->listing($session, $publisher)->canceled_at);
        $this->assertSame(SessionListingStatus::Canceled, $this->viewAt($session, $publisher)->status);
    }

    public function test_a_place_that_is_down_is_recorded_as_failed_and_tried_again(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $listing = $this->listing($session, $publisher);
        $this->script->misbehave($publisher->name(), 'post', 'throw');

        try {
            $this->runJob($listing);
            $this->fail('A destination that is down is tried again.');
        } catch (ListingNotPostedYet) {
        }
        $failed = $this->viewAt($session, $publisher);
        $this->assertSame([SessionListingStatus::Failed, SessionListingDue::Post], [$failed->status, $failed->due]);
        $this->assertStringContainsString('could not do that just now', (string) $failed->listing->failure);
        $this->assertStringNotContainsString('must not reach the record', (string) $failed->listing->failure);
        $this->script->misbehave($publisher->name(), 'post', 'none');
        $this->runJob($listing);

        $this->assertSame(2, $this->callsOf($publisher, 'post'));
        $this->assertSame(SessionListingStatus::Posted, $this->viewAt($session, $publisher)->status);
        $this->assertNull($this->listing($session, $publisher)->failure);
    }

    public function test_a_place_that_refuses_a_program_waits_in_the_task_list_until_it_is_marked_posted(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $session = $this->event();
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::ListingsToPost)?->reader();
        $this->assertNotNull($taskList);
        $before = $taskList->count();

        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $listing = $this->listing($session, $publisher);

        $this->assertSame(SessionListingStatus::Waiting, $this->viewAt($session, $publisher)->status);
        $this->assertSame($before + 1, $taskList->count());
        $item = $taskList->find($listing->publicId());
        $this->assertNotNull($item);
        $this->assertSame([$session->public_id, $publisher->id->value, SessionListingDue::Post], [$item->sessionListing?->sessionId->value, $item->sessionListing?->placeId->value, $item->sessionListing?->due]);
        $this->assertNull($item->person);
        $this->work([$session]);
        $this->assertSame(1, $this->callsOf($publisher, 'post'), 'A listing that waits is not asked again.');

        [, $admin] = $this->admin();
        $this->assertSame('posted', $this->listingIn($this->markListing($session, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);

        $this->assertNull($taskList->find($listing->publicId()));
        $this->assertSame($before, $taskList->count());
        $this->changeProgram($session, new ProgramChange('Intro to soldering, moved', null, null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['title']);
        $this->work([$session]);
        $again = array_values(array_filter($taskList->list(), static fn (TaskDetails $detail): bool => $detail->recordId->value === $listing->public_id));
        $this->assertSame([SessionListingDue::Change], array_map(static fn (TaskDetails $detail): ?SessionListingDue => $detail->sessionListing?->due, $again), 'A change waits for a person again.');
        $this->assertSame(0, $this->callsOf($publisher, 'change'), 'A listing posted by hand has no id at the destination to change.');
    }

    public function test_a_throw_holds_nothing_back(): void
    {
        $throwing = $this->publisher();
        $working = $this->publisher();
        $this->script->misbehave($throwing->name(), 'post', 'throw');
        $session = $this->event();

        $this->announce(HookName::SessionPublished, $session);
        try {
            $this->runJob($this->listing($session, $throwing));
        } catch (ListingNotPostedYet) {
        }
        $this->runJob($this->listing($session, $working));

        $this->assertNotNull($this->fresh($session)->published_at, 'The event stays published.');
        $this->assertSame(SessionListingStatus::Failed, $this->viewAt($session, $throwing)->status);
        $this->assertSame(SessionListingStatus::Posted, $this->viewAt($session, $working)->status);
    }

    public function test_a_plugin_that_is_off_is_asked_nothing_and_its_listings_stay_as_they_stand(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $before = $this->listing($session, $publisher);
        $this->given($publisher->name(), PluginState::Off);

        $this->changeProgram($session, new ProgramChange('Intro to soldering, moved', null, null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['title']);
        $this->work([$session]);
        $this->app->make(SessionRepository::class)->cancel($session, 'The teacher is ill.');
        $this->announce(HookName::SessionCanceled, $session);
        $this->work([$session]);

        $this->assertSame(['post'], array_map(static fn (string $call): string => explode(':', $call)[0], $this->calls($publisher)));
        $after = $this->listing($session, $publisher);
        $this->assertSame([$before->posted_digest, null], [$after->posted_digest, $after->canceled_at]);
        $this->assertSame(SessionListingStatus::Posted, $this->viewAt($session, $publisher)->status);
    }

    public function test_an_event_for_members_is_posted_in_the_short_form_and_no_listing_carries_a_person(): void
    {
        $publisher = $this->publisher();
        $members = $this->event('Members social', ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None, 'prices.nonmember' => null]);
        $program = $this->ground->twoPriceProgram($this->money(2500), $this->money(4000), $this->money(500));
        $session = $this->sessions->onlineClass($this->category, $program, $this->at(9));
        $instructors = $this->app->make(SessionInstructors::class)->of([$session])[$session->id] ?? [];
        $this->assertNotSame([], $instructors);

        foreach ([$members, $session] as $one) {
            $this->announce(HookName::SessionPublished, $one);
        }
        $this->work([$members, $session]);

        $handed = $this->script->listings[$publisher->name()];
        $this->assertCount(2, $handed);
        [$short, $whole] = $handed[0]->title === 'Members social' ? $handed : array_reverse($handed);
        $this->assertSame(['Members social', ''], [$short->title, $short->location]);
        $this->assertStringContainsString('members', strtolower($short->text), 'It says who it is for, as a visitor is told.');
        $this->assertSame('Online', $whole->location);
        $said = (string) json_encode([$short, $whole]);
        foreach ($instructors as $instructor) {
            $this->assertStringNotContainsString($instructor->display_name, $said, 'No instructor is named.');
        }
        $this->assertStringNotContainsString('meet.example.org', $said, 'No online link.');
    }

    public function test_a_transport_posts_a_published_a_changed_and_a_canceled_event_each_once(): void
    {
        [, $destination] = $this->transport();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $this->changeProgram($session, new ProgramChange('Intro to soldering, moved', null, null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['title']);
        $this->work([$session]);
        $this->app->make(SessionRepository::class)->cancel($session, 'The teacher is ill.');
        $this->announce(HookName::SessionCanceled, $session);
        $this->work([$session]);
        $this->announce(HookName::SessionCanceled, $session);
        $this->work([$session]);

        $texts = array_map(static fn (OutgoingMessage $message): string => (string) $message->text, $this->outbox->to($destination));
        $this->assertCount(3, $texts);
        $this->assertStringStartsWith('Intro to soldering, ', $texts[0]);
        $this->assertStringContainsString('The parking lot', $texts[0]);
        $this->assertStringStartsWith('Changed: Intro to soldering, moved, ', $texts[1]);
        $this->assertStringStartsWith('Canceled: Intro to soldering, moved, ', $texts[2]);
        foreach ($texts as $text) {
            $this->assertStringEndsWith(self::FRONTEND.'/sessions/'.$session->public_id, $text);
        }
    }

    public function test_a_plugin_held_on_a_developers_machine_is_no_place(): void
    {
        $publisher = $this->publisher();
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
        $this->app->forgetInstance(PluginRegistry::class);

        $destinations = $this->app->make(SessionListingDestinations::class)->all();

        $this->assertNotContains($publisher->id->value, array_map(static fn (SessionListingDestination $destination): string => $destination->id()->value, $destinations));
    }

    /**
     * The last listing a publisher was handed.
     *
     * @param  InstalledPlugin  $publisher  The publisher.
     */
    private function lastListing(InstalledPlugin $publisher): SessionListingRequest
    {
        $handed = $this->script->listings[$publisher->name()] ?? [];
        $last = end($handed);
        $this->assertInstanceOf(SessionListingRequest::class, $last);

        return $last;
    }

    /**
     * Run a listing's job once, as a worker would.
     *
     * @param  SessionListing  $listing  The listing.
     */
    private function runJob(SessionListing $listing): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:postSessionListing'), fn (): mixed => $this->app->call([new PostSessionListing($listing->public_id), 'handle']));
    }

    /**
     * A listing of a session at a destination as it stands now.
     *
     * @param  Session  $session  The session, the first of its run.
     * @param  InstalledPlugin  $plugin  The destination.
     */
    private function viewAt(Session $session, InstalledPlugin $plugin): SessionListingView
    {
        return $this->app->make(SessionListingRepository::class)->viewOf($this->listing($session, $plugin));
    }
}
