<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SessionListings\SessionListingDue;
use App\Enums\SessionListings\SessionListingStatus;
use App\Jobs\SessionListings\PostSessionListing;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Services\Notifications\QueuedJobTries;
use App\Services\SessionListings\SessionListingRepository;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\SessionListings\ListingNotPostedYet;
use App\Support\SessionListings\SessionListingView;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\SessionListings\HeldNamedLock;

/**
 * What keeps a listing from being posted twice or lost (docs/design.md EVT-13, EVT-38, QUE-3, P8): a
 * marking made while the listing's job holds it is refused as unavailable, and a publication whose run's
 * listings are held is tried again; a marking made while a call was out stands after the call; a transport
 * posts again only where its post would read otherwise; a plugin the registry will not hand out is tried
 * again where it is unavailable and otherwise waits with the words; a listing whose job runs out of tries
 * waits in the task list with the words; a session that is over is posted nowhere; and a listing posted by hand
 * waits again when its session is changed and when it is canceled.
 */
final class SessionListingGuardsTest extends SessionListingsTestCase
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
        [$publisher, $session, $listing] = $this->waiting();
        [, $admin] = $this->admin();
        $this->locks->held = [SessionListingRepository::LOCK.$listing->public_id];

        $this->markListing($session, $publisher, [], $admin)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertNull($this->stored(SessionListing::class)->whereKey($listing->id)->sole()->posted_at, 'Nothing is marked.');

        $other = $this->event('Intro to sewing');
        $this->locks->held = [SessionListingRepository::LOCK.'run.'.$other->id];
        try {
            $this->announce(HookName::SessionPublished, $other);
            $this->fail('A publication whose run is held is tried again.');
        } catch (ListingNotPostedYet) {
        }
        $this->assertSame(0, $this->stored(SessionListing::class)->where('session_id', $other->id)->count());
    }

    public function test_a_marking_made_while_a_call_was_out_stands_and_keeps_what_the_place_answered(): void
    {
        [, $session, $listing] = $this->waiting();
        $book = $this->app->make(SessionListingRepository::class);
        $before = $book->viewOf($listing);
        [$admin] = $this->admin();
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): SessionListingView|Refusal => $book->markPosted($this->listingOf($session), ActedBy::person($admin), null)));

        $this->actors->actingAs(FakeActorContext::job('queuedJob:postSessionListing'), static function () use ($book, $before): bool {
            $book->sent($before->listing, SessionListingDue::Post, (string) $before->digest, new PublishedSessionListing('outside-one', 'https://listings.example.org/outside-one'));

            return true;
        });

        $stored = $this->listingOf($session);
        $this->assertSame([$admin->id, 'outside-one', 'https://listings.example.org/outside-one'], [$stored->posted_by_person_id, $stored->external_reference, $stored->url], 'The marking stands beside what the place answered.');
        $this->assertSame($listing->id, $stored->id);
    }

    public function test_a_transport_posts_again_only_where_its_post_would_read_otherwise(): void
    {
        [, $place] = $this->transport();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        $this->changeProgram($session, new ProgramChange(null, 'Learn to solder a kit, and take it home.', null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['description']);
        $this->work([$session]);

        $this->assertCount(1, $this->outbox->to($place), 'The text is not in the post.');
    }

    public function test_a_plugin_the_registry_will_not_hand_out_is_tried_again_or_waits_with_the_words(): void
    {
        $unmade = $this->publisher();
        $unfit = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->script->misbehave($unmade->name(), 'make', 'throw');
        $manifest = $this->folders->root.'/'.$unfit->name().'/manifest.json';
        file_put_contents($manifest, (string) json_encode([...(array) json_decode((string) file_get_contents($manifest), true), 'contractVersion' => '99'], JSON_UNESCAPED_SLASHES));
        $this->readFolders();

        try {
            $this->runJob($this->listing($session, $unmade));
            $this->fail('A plugin that could not be made is tried again.');
        } catch (ListingNotPostedYet) {
        }
        $this->runJob($this->listing($session, $unfit));

        $this->assertSame(SessionListingStatus::Failed, $this->viewAt($session, $unmade)->status);
        $waiting = $this->viewAt($session, $unfit);
        $this->assertSame(SessionListingStatus::Waiting, $waiting->status);
        $this->assertStringContainsString('built for another version', (string) $waiting->listing->failure);
        $this->assertSame([], $this->calls($unmade));
        $this->assertSame([], $this->calls($unfit));
    }

    public function test_a_listing_whose_job_runs_out_of_tries_waits_in_the_task_list_with_the_words(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'throw');
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $listing = $this->listing($session, $publisher);
        $tries = $this->app->make(QueuedJobTries::class);

        $tries->start(5, 5);
        try {
            $this->runJob($listing);
        } finally {
            $tries->ended();
        }

        $view = $this->viewAt($session, $publisher);
        $this->assertSame([SessionListingStatus::Waiting, SessionListingDue::Post], [$view->status, $view->due]);
        $this->assertStringContainsString('Post it by hand', (string) $view->listing->failure);
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::ListingsToPost)?->reader();
        $this->assertNotNull($taskList);
        $this->assertContains($listing->public_id, array_map(static fn (TaskDetails $detail): string => $detail->recordId->value, $taskList->list()));
    }

    public function test_an_event_that_is_over_is_posted_nowhere(): void
    {
        $publisher = $this->publisher();
        $session = $this->sessions->event('Intro to soldering', [$this->category], self::elsewhere(), $this->at(1), ['description' => 'Learn to solder a kit.', 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]);
        $this->announce(HookName::SessionPublished, $session);
        $this->travel(3)->days();

        $this->work([$session]);

        $this->assertSame([], $this->calls($publisher));
        $this->assertSame(SessionListingStatus::NotPosted, $this->viewAt($session, $publisher)->status);
    }

    public function test_a_listing_posted_by_hand_waits_again_when_its_event_is_changed_and_when_it_is_canceled(): void
    {
        [$publisher, $session, $listing] = $this->waiting();
        [, $admin] = $this->admin();
        $this->assertSame('posted', $this->listingIn($this->markListing($session, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);

        $this->changeProgram($session, new ProgramChange('Intro to soldering, moved', null, null, false, null, false, null, null));
        $this->announce(HookName::SessionChanged, $session, ['title']);
        $this->work([$session]);
        $this->assertSame([SessionListingStatus::Waiting, SessionListingDue::Change], [$this->viewAt($session, $publisher)->status, $this->viewAt($session, $publisher)->due]);
        $this->assertSame('posted', $this->listingIn($this->markListing($session, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);
        $this->app->make(SessionRepository::class)->cancel($session, 'The teacher is ill.');
        $this->announce(HookName::SessionCanceled, $session);
        $this->work([$session]);

        $this->assertSame([SessionListingStatus::Waiting, SessionListingDue::Cancel], [$this->viewAt($session, $publisher)->status, $this->viewAt($session, $publisher)->due]);
        $this->assertSame('canceled', $this->listingIn($this->markListing($session, $publisher, [], $admin)->assertStatus(200), $publisher)['status'] ?? null);
        $this->assertSame(['post:'.$listing->public_id], array_map(static fn (string $call): string => substr($call, 0, strlen('post:'.$listing->public_id)), $this->calls($publisher)), 'The place was asked by program once.');
    }

    /**
     * A published session whose listing at a publisher that refuses a program waits for a person.
     *
     * @return array{0: InstalledPlugin, 1: Session, 2: SessionListing}
     */
    private function waiting(): array
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);

        return [$publisher, $session, $this->listing($session, $publisher)];
    }

    /**
     * The one listing of a session, read again.
     *
     * @param  Session  $session  The session.
     */
    private function listingOf(Session $session): SessionListing
    {
        return $this->stored(SessionListing::class)->where('session_id', $session->id)->sole();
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
     * A listing of a session at a place as it stands now.
     *
     * @param  Session  $session  The session, the first of its run.
     * @param  InstalledPlugin  $plugin  The place.
     */
    private function viewAt(Session $session, InstalledPlugin $plugin): SessionListingView
    {
        return $this->app->make(SessionListingRepository::class)->viewOf($this->listing($session, $plugin));
    }
}
