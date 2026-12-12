<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Contracts\Capabilities\PublishedEventListing;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\EventListings\EventListingDue;
use App\Enums\EventListings\EventListingStatus;
use App\Jobs\EventListings\PostEventListing;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingRepository;
use App\Services\Events\EventRepository;
use App\Services\Notifications\QueuedJobTries;
use App\Support\ActedBy;
use App\Support\EventListings\EventListingView;
use App\Support\EventListings\ListingNotPostedYet;
use App\Support\Events\EventInput;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\EventListings\HeldNamedLock;
use Tests\Support\FakeActorContext;

/**
 * What keeps a listing from being posted twice or lost (docs/design.md EVT-13, EVT-38, QUE-3, P8): a
 * marking made while the listing's job holds it is refused as unavailable, and a publication whose run's
 * listings are held is tried again; a marking made while a call was out stands after the call; a transport
 * posts again only where its post would read otherwise; a plugin the registry will not hand out is tried
 * again where it is unavailable and otherwise waits with the words; a listing whose job runs out of tries
 * waits in the task list with the words; an event that is over is posted nowhere; and a listing posted by hand
 * waits again when its event is changed and when it is canceled.
 */
final class EventListingGuardsTest extends EventListingsTestCase
{
    private HeldNamedLock $locks;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->locks = new HeldNamedLock($this->app->make(NamedLock::class));
        $this->swap(NamedLock::class, $this->locks);
    }

    public function test_a_marking_while_the_job_holds_the_listing_is_refused_and_a_publication_whose_run_is_held_is_tried_again(): void
    {
        [$publisher, $event, $listing] = $this->waiting();
        [, $admin] = $this->admin();
        $this->locks->held = [EventListingRepository::LOCK.$listing->public_id];

        $this->markListing($event, $publisher, [], $admin)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertNull($this->stored(EventListing::class)->whereKey($listing->id)->sole()->posted_at, 'Nothing is marked.');

        $other = $this->event('Intro to sewing');
        $this->locks->held = [EventListingRepository::LOCK.'run.'.$other->id];
        try {
            $this->announce(HookName::EventPublished, $other);
            $this->fail('A publication whose run is held is tried again.');
        } catch (ListingNotPostedYet) {
        }
        $this->assertSame(0, $this->stored(EventListing::class)->where('event_id', $other->id)->count());
    }

    public function test_a_marking_made_while_a_call_was_out_stands_and_keeps_what_the_place_answered(): void
    {
        [, $event, $listing] = $this->waiting();
        $book = $this->app->make(EventListingRepository::class);
        $before = $book->viewOf($listing);
        [$admin] = $this->admin();
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): EventListingView|Refusal => $book->markPosted($this->listingOf($event), ActedBy::person($admin), null)));

        $this->actors->actingAs(FakeActorContext::job('queuedJob:postEventListing'), static function () use ($book, $before): bool {
            $book->sent($before->listing, EventListingDue::Post, (string) $before->digest, new PublishedEventListing('outside-one', 'https://listings.example.org/outside-one'));

            return true;
        });

        $stored = $this->listingOf($event);
        $this->assertSame([$admin->id, 'outside-one', 'https://listings.example.org/outside-one'], [$stored->posted_by_person_id, $stored->outside_reference, $stored->address], 'The marking stands beside what the place answered.');
        $this->assertSame($listing->id, $stored->id);
    }

    public function test_a_transport_posts_again_only_where_its_post_would_read_otherwise(): void
    {
        [, $place] = $this->transport();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        $this->change($event, new EventInput(sent: ['description'], description: 'Learn to solder a kit, and take it home.'));
        $this->announce(HookName::EventChanged, $event, ['description']);
        $this->work([$event]);

        $this->assertCount(1, $this->outbox->to($place), 'The text is not in the post.');
    }

    public function test_a_plugin_the_registry_will_not_hand_out_is_tried_again_or_waits_with_the_words(): void
    {
        $unmade = $this->publisher();
        $unfit = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->script->misbehave($unmade->name(), 'make', 'throw');
        $manifest = $this->folders->root.'/'.$unfit->name().'/manifest.json';
        file_put_contents($manifest, (string) json_encode([...(array) json_decode((string) file_get_contents($manifest), true), 'contractVersion' => '9'], JSON_UNESCAPED_SLASHES));
        $this->readFolders();

        try {
            $this->runJob($this->listing($event, $unmade));
            $this->fail('A plugin that could not be made is tried again.');
        } catch (ListingNotPostedYet) {
        }
        $this->runJob($this->listing($event, $unfit));

        $this->assertSame(EventListingStatus::Failed, $this->viewAt($event, $unmade)->status);
        $waiting = $this->viewAt($event, $unfit);
        $this->assertSame(EventListingStatus::Waiting, $waiting->status);
        $this->assertStringContainsString('built for another version', (string) $waiting->listing->failure);
        $this->assertSame([], $this->calls($unmade));
        $this->assertSame([], $this->calls($unfit));
    }

    public function test_a_listing_whose_job_runs_out_of_tries_waits_in_the_task_list_with_the_words(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'throw');
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $listing = $this->listing($event, $publisher);
        $tries = $this->app->make(QueuedJobTries::class);

        $tries->start(5, 5);
        try {
            $this->runJob($listing);
        } finally {
            $tries->ended();
        }

        $view = $this->viewAt($event, $publisher);
        $this->assertSame([EventListingStatus::Waiting, EventListingDue::Post], [$view->status, $view->due]);
        $this->assertStringContainsString('Post it by hand', (string) $view->listing->failure);
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::ListingsToPost)?->reader();
        $this->assertNotNull($taskList);
        $this->assertContains($listing->public_id, array_map(static fn (TaskDetails $detail): string => $detail->recordId->value, $taskList->list()));
    }

    public function test_an_event_that_is_over_is_posted_nowhere(): void
    {
        $publisher = $this->publisher();
        $event = $this->events->event('Intro to soldering', [$this->category], self::elsewhere(), $this->at(1), ['description' => 'Learn to solder a kit.', 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]);
        $this->announce(HookName::EventPublished, $event);
        $this->travel(3)->days();

        $this->work([$event]);

        $this->assertSame([], $this->calls($publisher));
        $this->assertSame(EventListingStatus::NotPosted, $this->viewAt($event, $publisher)->status);
    }

    public function test_a_listing_posted_by_hand_waits_again_when_its_event_is_changed_and_when_it_is_canceled(): void
    {
        [$publisher, $event, $listing] = $this->waiting();
        [, $admin] = $this->admin();
        $this->assertSame('posted', $this->listingIn($this->markListing($event, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);

        $this->change($event, new EventInput(sent: ['title'], title: 'Intro to soldering, moved'));
        $this->announce(HookName::EventChanged, $event, ['title']);
        $this->work([$event]);
        $this->assertSame([EventListingStatus::Waiting, EventListingDue::Change], [$this->viewAt($event, $publisher)->status, $this->viewAt($event, $publisher)->due]);
        $this->assertSame('posted', $this->listingIn($this->markListing($event, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);
        $this->app->make(EventRepository::class)->cancel($event, 'The teacher is ill.');
        $this->announce(HookName::EventCanceled, $event);
        $this->work([$event]);

        $this->assertSame([EventListingStatus::Waiting, EventListingDue::Cancel], [$this->viewAt($event, $publisher)->status, $this->viewAt($event, $publisher)->due]);
        $this->assertSame('canceled', $this->listingIn($this->markListing($event, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);
        $this->assertSame(['post:'.$listing->public_id], array_map(static fn (string $call): string => substr($call, 0, strlen('post:'.$listing->public_id)), $this->calls($publisher)), 'The place was asked by program once.');
    }

    /**
     * A published event whose listing at a publisher that refuses a program waits for a person.
     *
     * @return array{0: InstalledPlugin, 1: Event, 2: EventListing}
     */
    private function waiting(): array
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);

        return [$publisher, $event, $this->listing($event, $publisher)];
    }

    /**
     * The one listing of an event, read again.
     *
     * @param  Event  $event  The event.
     */
    private function listingOf(Event $event): EventListing
    {
        return $this->stored(EventListing::class)->where('event_id', $event->id)->sole();
    }

    /**
     * Change an event as the events part changes it.
     *
     * @param  Event  $event  The event.
     * @param  EventInput  $input  What changes.
     */
    private function change(Event $event, EventInput $input): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->change($event, $input));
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
        return $this->app->make(EventListingRepository::class)->viewOf($this->listing($event, $plugin));
    }
}
