<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\QueueKey;
use App\Enums\EnvironmentName;
use App\Enums\EventListings\EventListingDue;
use App\Enums\EventListings\EventListingStatus;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventRepeatPattern;
use App\Enums\Integrations\PluginState;
use App\Jobs\EventListings\PostEventListing;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingBook;
use App\Services\EventListings\EventListingPlaces;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepeats;
use App\Services\Integrations\PluginRegistry;
use App\Support\Database\RuntimeEnvironment;
use App\Support\EventListings\EventListingPlace;
use App\Support\EventListings\EventListingView;
use App\Support\EventListings\ListingNotPostedYet;
use App\Support\Events\EventInput;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * Each published event is posted to every place (docs/design.md EVT-13, EVT-38, EVT-15, SLK-5, QUE-3,
 * INT-11, INT-15, P8): once to a publisher and once to a transport's shared places; nowhere for a draft or
 * a private event; to the places in use when it was published and no others; a run of repeats as one
 * listing; once though a job runs twice; changed only where what it says changed; canceled when it is; a
 * place that is down tried again, one that takes it only by hand waiting in the queue, and a throw holding
 * nothing back; a plugin closing down changing and canceling and posting nothing new, one out of use asked
 * nothing; an event for members in the short form, and nothing of a person in any listing; and a plugin
 * held on a developer's machine no place.
 *
 * Repeating an event 52 times and working each repeat's jobs takes seconds, so that test is in the group
 * `slow`.
 */
final class EventListingRunTest extends EventListingsTestCase
{
    public function test_a_published_event_is_posted_once_to_a_publisher_and_once_to_a_transports_place(): void
    {
        $publisher = $this->publisher();
        [$transport, $place] = $this->transport();
        $event = $this->event();

        $this->announce(HookName::EventPublished, $event);
        $this->assertSame(2, $this->work([$event]));
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'));
        $posted = $this->listing($event, $publisher);
        $this->assertStringStartsWith('scripted-'.$posted->public_id.'.1.post.', (string) $posted->outside_reference, 'The key is the listing, its round, the call and the digest.');
        $this->assertNotNull($posted->posted_digest);
        $carried = $this->outbox->to($place);
        $this->assertCount(1, $carried, 'One post to the shared place.');
        $this->assertStringStartsWith('Intro to soldering, ', (string) $carried[0]->text);
        $this->assertStringEndsWith(self::FRONTEND.'/events/'.$event->public_id, (string) $carried[0]->text);
        $this->assertNull($this->listing($event, $transport)->address);
        $this->assertNotNull($this->listing($event, $transport)->posted_at);
    }

    public function test_a_draft_and_a_private_event_are_posted_nowhere(): void
    {
        $publisher = $this->publisher();
        $draft = $this->event(publish: false);
        $private = $this->event('A private booking', ['private' => true, 'registration' => EventRegistration::None], publish: false);

        $this->announce(HookName::EventPublished, $draft);
        $this->announce(HookName::EventPublished, $private);
        $this->announce(HookName::EventChanged, $draft);

        $this->assertSame(0, $this->stored(EventListing::class)->whereIn('event_id', [$draft->id, $private->id])->count());
        $this->assertSame([], $this->calls($publisher));
    }

    public function test_a_place_taken_into_use_after_the_event_was_published_is_no_place_of_it(): void
    {
        $first = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $later = $this->publisher();

        $this->change($event, new EventInput(sent: ['title'], title: 'Intro to soldering, moved'));
        $this->announce(HookName::EventChanged, $event, ['title']);
        $this->work([$event]);

        $this->assertSame(1, $this->callsOf($first, 'change'));
        $this->assertSame([], $this->calls($later));
        $this->assertSame(1, $this->stored(EventListing::class)->where('event_id', $event->id)->count());
    }

    #[Group('slow')]
    public function test_a_run_of_52_repeats_is_posted_once_and_a_change_to_one_repeat_changes_the_runs_listing(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        $repeats = $this->app->make(EventRepeats::class)->repeat($event, EventRepeatPattern::EveryWeeks, 1, EventRepeats::MOST_TIMES, allowDoubleBooking: true);
        $this->assertIsArray($repeats);
        $this->assertCount(52, $repeats);
        foreach ($repeats as $repeat) {
            $this->announce(HookName::EventPublished, $repeat);
        }
        $this->work([$event]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'), 'The run is posted once.');
        $this->assertSame(1, $this->callsOf($publisher, 'change'), 'Its dates are added once.');
        $this->assertSame(1, $this->stored(EventListing::class)->whereIn('event_id', [$event->id, ...array_map(static fn (Event $repeat): int => $repeat->id, $repeats)])->count());
        $this->assertCount(53, $this->lastListing($publisher)->meetings, 'The listing names each date of the run.');

        $this->app->make(EventBook::class)->cancel($repeats[10], 'The room is booked.');
        $this->announce(HookName::EventCanceled, $repeats[10]);
        $this->work([$event]);

        $this->assertSame(2, $this->callsOf($publisher, 'change'), 'A canceled repeat changes the run\'s listing.');
        $this->assertSame(0, $this->callsOf($publisher, 'cancel'));
        $this->assertCount(52, $this->lastListing($publisher)->meetings);
    }

    public function test_a_job_run_twice_posts_once(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $listing = $this->listing($event, $publisher);

        $this->runJob($listing);
        $this->runJob($listing);

        $this->assertSame(1, $this->callsOf($publisher, 'post'));
    }

    public function test_a_change_is_posted_only_where_what_the_listing_says_changed(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        $this->change($event, new EventInput(sent: ['seats'], seats: 12));
        $this->announce(HookName::EventChanged, $event, ['seats']);
        $this->work([$event]);
        $this->assertSame(0, $this->callsOf($publisher, 'change'), 'The seats are not in the listing.');

        $this->change($event, new EventInput(sent: ['description'], description: 'Learn to solder a kit, and take it home.'));
        $this->announce(HookName::EventChanged, $event, ['description']);
        $this->work([$event]);

        $this->assertSame(1, $this->callsOf($publisher, 'change'));
        $this->assertSame('Learn to solder a kit, and take it home.', $this->lastListing($publisher)->text);
        $this->assertSame(EventListingStatus::Posted, $this->viewAt($event, $publisher)->status);
    }

    public function test_a_canceled_event_cancels_its_listing(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        $this->app->make(EventBook::class)->cancel($event, 'The teacher is ill.');
        $this->announce(HookName::EventCanceled, $event);
        $this->work([$event]);
        $this->announce(HookName::EventCanceled, $event);
        $this->work([$event]);

        $this->assertSame(1, $this->callsOf($publisher, 'cancel'));
        $this->assertNotNull($this->listing($event, $publisher)->canceled_at);
        $this->assertSame(EventListingStatus::Canceled, $this->viewAt($event, $publisher)->status);
    }

    public function test_a_place_that_is_down_is_recorded_as_failed_and_tried_again(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $listing = $this->listing($event, $publisher);
        $this->script->misbehave($publisher->name(), 'post', 'throw');

        try {
            $this->runJob($listing);
            $this->fail('A place that is down is tried again.');
        } catch (ListingNotPostedYet) {
        }
        $failed = $this->viewAt($event, $publisher);
        $this->assertSame([EventListingStatus::Failed, EventListingDue::Post], [$failed->status, $failed->due]);
        $this->assertStringContainsString('could not do that just now', (string) $failed->listing->failure);
        $this->assertStringNotContainsString('must not reach the record', (string) $failed->listing->failure);
        $this->script->misbehave($publisher->name(), 'post', 'none');
        $this->runJob($listing);

        $this->assertSame(2, $this->callsOf($publisher, 'post'));
        $this->assertSame(EventListingStatus::Posted, $this->viewAt($event, $publisher)->status);
        $this->assertNull($this->listing($event, $publisher)->failure);
    }

    public function test_a_place_that_refuses_a_program_waits_in_the_queue_until_it_is_marked_posted(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $event = $this->event();
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::ListingsToPost)?->reader();
        $this->assertNotNull($queue);
        $before = $queue->count();

        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $listing = $this->listing($event, $publisher);

        $this->assertSame(EventListingStatus::Waiting, $this->viewAt($event, $publisher)->status);
        $this->assertSame($before + 1, $queue->count());
        $item = $queue->find($listing->publicId());
        $this->assertNotNull($item);
        $this->assertSame([$event->public_id, $publisher->id->value, EventListingDue::Post], [$item->eventListing?->eventId->value, $item->eventListing?->placeId->value, $item->eventListing?->due]);
        $this->assertNull($item->person);
        $this->work([$event]);
        $this->assertSame(1, $this->callsOf($publisher, 'post'), 'A listing that waits is not asked again.');

        [, $admin] = $this->admin();
        $this->callOperation('PUT', '/api/v1/events/'.$event->public_id.'/listings/'.$publisher->id->value.'/posting', [], $admin)->assertStatus(200)->assertJsonPath('status', 'posted');

        $this->assertNull($queue->find($listing->publicId()));
        $this->assertSame($before, $queue->count());
        $this->change($event, new EventInput(sent: ['title'], title: 'Intro to soldering, moved'));
        $this->announce(HookName::EventChanged, $event, ['title']);
        $this->work([$event]);
        $again = array_values(array_filter($queue->items(), static fn (QueueFact $fact): bool => $fact->recordId->value === $listing->public_id));
        $this->assertSame([EventListingDue::Change], array_map(static fn (QueueFact $fact): ?EventListingDue => $fact->eventListing?->due, $again), 'A change waits for a person again.');
        $this->assertSame(0, $this->callsOf($publisher, 'change'), 'A listing posted by hand has no id at the place to change.');
    }

    public function test_a_throw_holds_nothing_back(): void
    {
        $throwing = $this->publisher();
        $working = $this->publisher();
        $this->script->misbehave($throwing->name(), 'post', 'throw');
        $event = $this->event();

        $this->announce(HookName::EventPublished, $event);
        try {
            $this->runJob($this->listing($event, $throwing));
        } catch (ListingNotPostedYet) {
        }
        $this->runJob($this->listing($event, $working));

        $this->assertNotNull($this->fresh($event)->published_at, 'The event stays published.');
        $this->assertSame(EventListingStatus::Failed, $this->viewAt($event, $throwing)->status);
        $this->assertSame(EventListingStatus::Posted, $this->viewAt($event, $working)->status);
    }

    public function test_a_plugin_closing_down_changes_and_cancels_and_posts_nothing_new(): void
    {
        $publisher = $this->publisher();
        $posted = $this->event();
        $this->announce(HookName::EventPublished, $posted);
        $this->work([$posted]);
        $waiting = $this->event('Intro to sewing');
        $this->announce(HookName::EventPublished, $waiting);
        $this->given($publisher->name(), PluginState::Closing);

        $this->work([$waiting]);
        $this->change($posted, new EventInput(sent: ['title'], title: 'Intro to soldering, moved'));
        $this->announce(HookName::EventChanged, $posted, ['title']);
        $this->work([$posted]);
        $this->app->make(EventBook::class)->cancel($posted, 'The teacher is ill.');
        $this->announce(HookName::EventCanceled, $posted);
        $this->work([$posted]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'), 'Nothing new is posted.');
        $this->assertSame(1, $this->callsOf($publisher, 'change'));
        $this->assertSame(1, $this->callsOf($publisher, 'cancel'));
        $this->assertNotContains($this->listing($waiting, $publisher)->public_id, array_map(static fn (string $call): string => explode('.', substr($call, strlen('post:')))[0], $this->calls($publisher)));
        $this->assertNotContains($publisher->id->value, array_map(static fn (EventListingPlace $place): string => $place->id()->value, $this->app->make(EventListingPlaces::class)->all()), 'A plugin closing down is no place of a new event.');
    }

    public function test_a_plugin_out_of_use_is_asked_nothing_and_its_listings_stay_as_they_stand(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $before = $this->listing($event, $publisher);
        $this->given($publisher->name(), PluginState::Off);

        $this->change($event, new EventInput(sent: ['title'], title: 'Intro to soldering, moved'));
        $this->announce(HookName::EventChanged, $event, ['title']);
        $this->work([$event]);
        $this->app->make(EventBook::class)->cancel($event, 'The teacher is ill.');
        $this->announce(HookName::EventCanceled, $event);
        $this->work([$event]);

        $this->assertSame(['post'], array_map(static fn (string $call): string => explode(':', $call)[0], $this->calls($publisher)));
        $after = $this->listing($event, $publisher);
        $this->assertSame([$before->posted_digest, null], [$after->posted_digest, $after->canceled_at]);
        $this->assertSame(EventListingStatus::Posted, $this->viewAt($event, $publisher)->status);
    }

    public function test_an_event_for_members_is_posted_in_the_short_form_and_no_listing_carries_a_person(): void
    {
        $publisher = $this->publisher();
        $members = $this->event('Members social', ['audience' => EventAudience::Members, 'registration' => EventRegistration::None, 'prices.nonmember' => null]);
        $course = $this->ground->twoPriceCourse($this->money(2500), $this->money(4000), $this->money(500));
        $class = $this->events->onlineClass($this->category, $course, $this->at(9));
        $instructors = $this->app->make(EventInstructors::class)->of([$class])[$class->id] ?? [];
        $this->assertNotSame([], $instructors);

        foreach ([$members, $class] as $event) {
            $this->announce(HookName::EventPublished, $event);
        }
        $this->work([$members, $class]);

        $handed = $this->script->listings[$publisher->name()];
        $this->assertCount(2, $handed);
        [$short, $whole] = $handed[0]->title === 'Members social' ? $handed : array_reverse($handed);
        $this->assertSame(['Members social', ''], [$short->title, $short->place]);
        $this->assertStringContainsString('members', strtolower($short->text), 'It says who it is for, as a visitor is told.');
        $this->assertSame('Online', $whole->place);
        $said = (string) json_encode([$short, $whole]);
        foreach ($instructors as $instructor) {
            $this->assertStringNotContainsString($instructor->display_name, $said, 'No instructor is named.');
        }
        $this->assertStringNotContainsString('meet.example.org', $said, 'No online link.');
    }

    public function test_a_transport_posts_a_published_a_changed_and_a_canceled_event_each_once(): void
    {
        [, $place] = $this->transport();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        $this->change($event, new EventInput(sent: ['title'], title: 'Intro to soldering, moved'));
        $this->announce(HookName::EventChanged, $event, ['title']);
        $this->work([$event]);
        $this->app->make(EventBook::class)->cancel($event, 'The teacher is ill.');
        $this->announce(HookName::EventCanceled, $event);
        $this->work([$event]);
        $this->announce(HookName::EventCanceled, $event);
        $this->work([$event]);

        $texts = array_map(static fn (OutgoingMessage $message): string => (string) $message->text, $this->outbox->to($place));
        $this->assertCount(3, $texts);
        $this->assertStringStartsWith('Intro to soldering, ', $texts[0]);
        $this->assertStringContainsString('The parking lot', $texts[0]);
        $this->assertStringStartsWith('Changed: Intro to soldering, moved, ', $texts[1]);
        $this->assertStringStartsWith('Canceled: Intro to soldering, moved, ', $texts[2]);
        foreach ($texts as $text) {
            $this->assertStringEndsWith(self::FRONTEND.'/events/'.$event->public_id, $text);
        }
    }

    public function test_a_plugin_held_on_a_developers_machine_is_no_place(): void
    {
        $publisher = $this->publisher();
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
        $this->app->forgetInstance(PluginRegistry::class);

        $places = $this->app->make(EventListingPlaces::class)->all();

        $this->assertNotContains($publisher->id->value, array_map(static fn (EventListingPlace $place): string => $place->id()->value, $places));
    }

    /**
     * The last listing a publisher was handed.
     *
     * @param  InstalledPlugin  $publisher  The publisher.
     */
    private function lastListing(InstalledPlugin $publisher): EventListingRequest
    {
        $handed = $this->script->listings[$publisher->name()] ?? [];
        $last = end($handed);
        $this->assertInstanceOf(EventListingRequest::class, $last);

        return $last;
    }

    /**
     * Change an event as the events part changes it.
     *
     * @param  Event  $event  The event.
     * @param  EventInput  $input  What changes.
     */
    private function change(Event $event, EventInput $input): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->change($event, $input));
    }

    /**
     * Run a listing's job once, as a worker would.
     *
     * @param  EventListing  $listing  The listing.
     */
    private function runJob(EventListing $listing): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:postEventListing'), fn (): mixed => $this->app->call([new PostEventListing($listing->public_id), 'handle']));
    }

    /**
     * A listing of an event at a place as it stands now.
     *
     * @param  Event  $event  The event, the first of its run.
     * @param  InstalledPlugin  $plugin  The place.
     */
    private function viewAt(Event $event, InstalledPlugin $plugin): EventListingView
    {
        return $this->app->make(EventListingBook::class)->viewOf($this->listing($event, $plugin));
    }
}
