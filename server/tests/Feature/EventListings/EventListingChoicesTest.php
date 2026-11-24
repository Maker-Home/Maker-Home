<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventType;
use App\Enums\Events\RecurrenceFrequency;
use App\Jobs\EventListings\PostEventListing;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingPlaces;
use App\Services\EventListings\EventPublisherDefaultBook;
use App\Services\Events\EventBook;
use App\Services\Events\EventRepeats;
use App\Support\EventListings\ListingNotPostedYet;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Where an event is posted (docs/design.md EVT-13, EVT-38, EVT-15, EVT-1): a place's default by type of
 * event, which a choice on the event beats either way and a place left out follows; the choices of the
 * event a new one starts from; a repeat and a place that is no option refused; a place switched off after
 * publishing canceled there and posted afresh when switched back on; and the listings an admin reads of an
 * event, with each status, what to post by hand while one waits, the key that marked one posted to a reader
 * who may see keys, and a repeat answering its run's.
 */
final class EventListingChoicesTest extends EventListingsTestCase
{
    public function test_a_default_off_for_classes_keeps_a_new_class_off_that_place_and_leaves_a_general_event_on(): void
    {
        $publisher = $this->publisher();
        $this->defaults($publisher, false, true);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('Intro class', [$this->category], self::elsewhere(), $this->at(7), ['courseId' => $course->id]);
        $general = $this->event();

        $this->announce(HookName::EventPublished, $class);
        $this->announce(HookName::EventPublished, $general);
        $this->work([$class, $general]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'));
        $this->assertNotNull($this->listing($general, $publisher)->posted_at);
        $this->assertSame([false, null], [$this->listing($class, $publisher)->chosen_posted, $this->listing($class, $publisher)->posted_at]);
    }

    public function test_a_choice_on_the_event_beats_the_default_either_way(): void
    {
        $off = $this->publisher();
        $on = $this->publisher();
        $this->defaults($off, true, false);
        [, $admin] = $this->admin();

        $made = $this->create(['listingChoices' => [['publisherId' => $off->id->value, 'posted' => true], ['publisherId' => $on->id->value, 'posted' => false]]], $admin)->assertStatus(201);

        $this->assertEquals([$off->id->value => true, $on->id->value => false], $this->postedIn($made));
        $event = $this->eventOf($made);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->publish($event));
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $this->assertSame([1, 0], [$this->callsOf($off, 'post'), $this->callsOf($on, 'post')]);
    }

    public function test_a_place_left_out_follows_its_default(): void
    {
        $chosen = $this->publisher();
        $left = $this->publisher();
        $this->defaults($left, true, false);
        [, $admin] = $this->admin();
        $made = $this->create(['listingChoices' => [['publisherId' => $left->id->value, 'posted' => true]]], $admin)->assertStatus(201);
        $path = '/api/v1/events/'.$made->json('id');

        $changed = $this->callOperationFromRead('PATCH', $path, ['listingChoices' => [['publisherId' => $chosen->id->value, 'posted' => false]]], $admin)->assertStatus(200);

        $this->assertEquals([$chosen->id->value => false, $left->id->value => false], $this->postedIn($changed), 'The choices are sent whole: the place left out follows its default.');
    }

    public function test_an_event_started_from_another_takes_its_choices(): void
    {
        $publisher = $this->publisher();
        [, $admin] = $this->admin();
        $first = $this->create(['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => false]]], $admin)->assertStatus(201);

        $second = $this->create(['fromEventId' => $first->json('id')], $admin)->assertStatus(201);

        $this->assertSame([$publisher->id->value => false], $this->postedIn($second));
        $this->assertFalse($this->listing($this->eventOf($second), $publisher)->chosen_posted);
    }

    public function test_a_repeat_takes_no_choice_of_its_own(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $repeats = $this->app->make(EventRepeats::class)->repeat($event, RecurrenceFrequency::Weekly, 1, [], [], 2, null, allowDoubleBooking: true);
        $this->assertIsArray($repeats);
        [, $admin] = $this->admin();

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$repeats[0]->public_id, ['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => false]]], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.listingChoices', 'Posted with the first event of its run.');
    }

    public function test_a_place_that_is_no_option_of_the_event_is_refused(): void
    {
        $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $later = $this->publisher();
        [, $admin] = $this->admin();
        $title = 'Unknown place '.$this->unknownId()->value;

        $this->create(['title' => $title, 'listingChoices' => [['publisherId' => $this->unknownId()->value, 'posted' => true]]], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['listingChoices' => [['publisherId' => $later->id->value, 'posted' => true]]], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame(0, $this->stored(Event::class)->where('title', $title)->count());
        $this->assertSame(0, $this->stored(EventListing::class)->where('event_id', $event->id)->where('plugin_id', $later->recordId)->count(), 'A place taken into use after publishing is no option of the event.');
    }

    public function test_a_place_switched_off_after_publishing_is_canceled_there_and_switched_on_again_is_posted_afresh(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        [, $admin] = $this->admin();
        $path = '/api/v1/events/'.$event->public_id;

        $this->callOperationFromRead('PATCH', $path, ['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => false]]], $admin)->assertStatus(200);
        $this->work([$event]);
        $this->assertSame(1, $this->callsOf($publisher, 'cancel'));
        $this->assertNotNull($this->listing($event, $publisher)->canceled_at);
        $off = $this->read($event, $admin);
        $this->assertSame([false, 'canceled'], [$off->json('listings.0.posted'), $off->json('listings.0.status')]);

        $this->callOperationFromRead('PATCH', $path, ['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => true]]], $admin)->assertStatus(200);
        $this->work([$event]);

        $this->assertSame(2, $this->callsOf($publisher, 'post'));
        $listing = $this->listing($event, $publisher);
        $this->assertSame([2, null], [$listing->round, $listing->canceled_at]);
        $this->assertStringStartsWith('scripted-'.$listing->public_id.'.2.post.', (string) $listing->outside_reference, 'Posted afresh, in its new round.');
        $this->read($event, $admin)->assertJsonPath('listings.0.status', 'posted')->assertJsonPath('listings.0.posted', true);
    }

    public function test_the_read_answers_each_listing_where_it_stands_with_what_to_post_while_it_waits(): void
    {
        $sent = $this->publisher();
        $byHand = $this->publisher();
        $down = $this->publisher();
        $off = $this->publisher();
        $this->script->misbehave($byHand->name(), 'post', 'refuse');
        $this->script->misbehave($down->name(), 'post', 'throw');
        [, $admin] = $this->admin();
        $made = $this->create(['listingChoices' => [['publisherId' => $off->id->value, 'posted' => false]]], $admin)->assertStatus(201);
        $event = $this->eventOf($made);
        $this->assertSame(['notPosted'], array_values(array_unique(array_column((array) $made->json('listings'), 'status'))), 'Before publishing every place is not posted yet.');
        $this->assertSame(array_map(static fn (InstalledPlugin $plugin): string => $plugin->id->value, $this->byName([$sent, $byHand, $down, $off])), array_column(array_column((array) $made->json('listings'), 'publisher'), 'id'));

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->publish($event));
        $this->announce(HookName::EventPublished, $event);
        $this->assertEquals([$sent->id->value => 'pending', $byHand->id->value => 'pending', $down->id->value => 'pending', $off->id->value => 'notPosted'], $this->statusesIn($this->read($event, $admin)));
        foreach ([$sent, $byHand, $down] as $plugin) {
            $this->runJob($this->listing($event, $plugin));
        }
        $read = $this->read($event, $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertEquals([$sent->id->value => 'posted', $byHand->id->value => 'waiting', $down->id->value => 'failed', $off->id->value => 'notPosted'], $this->statusesIn($read));
        foreach ((array) $read->json('listings') as $listing) {
            if ($listing['publisher']['id'] === $byHand->id->value) {
                $this->assertSame(['Intro to soldering', self::FRONTEND.'/events/'.$event->public_id], [$listing['prepared']['title'], $listing['prepared']['link']]);
                $this->assertSame('post', $listing['due']);
            } else {
                $this->assertNull($listing['prepared']);
            }
        }
        $this->app->make(EventBook::class)->cancel($event, 'The teacher is ill.');
        $this->announce(HookName::EventCanceled, $event);
        $this->runJob($this->listing($event, $sent));
        $this->assertSame('canceled', $this->statusesIn($this->read($event, $admin))[$sent->id->value]);
    }

    public function test_the_key_that_marked_a_listing_posted_is_read_only_by_a_reader_who_may_see_keys(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/listings/'.$publisher->id->value.'/markPosted', [], KeysAlone::headers($made))->assertStatus(200);
        [, $admin] = $this->admin();
        [, $keys] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::SystemIntegrationKeyView]);

        $this->read($event, $admin)->assertJsonPath('listings.0.status', 'posted')->assertJsonPath('listings.0.postedByIntegrationKeyId', null);
        $this->read($event, $keys)->assertJsonPath('listings.0.postedByIntegrationKeyId', $made->key->public_id);
    }

    public function test_a_repeat_answers_its_runs_listings(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $repeats = $this->app->make(EventRepeats::class)->repeat($event, RecurrenceFrequency::Weekly, 1, [], [], 2, null, allowDoubleBooking: true);
        $this->assertIsArray($repeats);
        [, $admin] = $this->admin();

        $repeat = $this->read($repeats[0], $admin);

        $this->assertSame($this->read($event, $admin)->json('listings'), $repeat->json('listings'));
        $this->assertSame([$publisher->id->value, 'pending', 'change'], [$repeat->json('listings.0.publisher.id'), $repeat->json('listings.0.status'), $repeat->json('listings.0.due')], 'The run\'s listing now names the repeat\'s date too.');
    }

    public function test_the_list_of_events_leaves_out_where_each_is_posted(): void
    {
        $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        [, $admin] = $this->admin();

        $listed = $this->callOperation('GET', '/api/v1/managedEvents?limit=100', headers: $admin)->assertStatus(200);

        foreach ((array) $listed->json('items') as $item) {
            $this->assertArrayNotHasKey('listings', $item);
        }
        $this->assertCount(1, (array) $this->read($event, $admin)->json('listings'));
    }

    /**
     * Set a place's defaults, as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The place.
     * @param  bool  $class  Whether it posts a class.
     * @param  bool  $generalEvent  Whether it posts a general event.
     */
    private function defaults(InstalledPlugin $plugin, bool $class, bool $generalEvent): void
    {
        $place = $this->app->make(EventListingPlaces::class)->ofRecord((int) $plugin->recordId);
        $this->assertNotNull($place);
        $this->actors->actingAs(FakeActorContext::person(), function () use ($place, $class, $generalEvent): bool {
            $this->app->make(EventPublisherDefaultBook::class)->set($place, [EventType::ClassOfCourse->value => $class, EventType::GeneralEvent->value => $generalEvent]);

            return true;
        });
    }

    /**
     * Make a general event through the API, a draft for everyone, free.
     *
     * @param  array<string, mixed>  $body  Any more of its body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function create(array $body, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events', [
            'title' => 'Intro to soldering',
            'categoryIds' => [$this->category->id],
            'prices' => ['member' => ['amount' => 0, 'currency' => $this->money(0)->currency], 'nonmember' => ['amount' => 0, 'currency' => $this->money(0)->currency]],
            'place' => ['type' => 'elsewhere', 'words' => 'The back room'],
            'meetings' => [['startsAt' => self::iso($this->at(7)), 'endsAt' => self::iso($this->at(7, 20))]],
            ...$body,
        ], [...$headers, 'Idempotency-Key' => 'event-'.$this->unknownId()->value]);
    }

    /**
     * Read an event as an admin reads it.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $headers  Who reads.
     * @return TestResponse<Response>
     */
    private function read(Event $event, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $headers)->assertStatus(200);
    }

    /**
     * The event an answer names.
     *
     * @param  TestResponse<Response>  $answer  An answer of an event.
     */
    private function eventOf(TestResponse $answer): Event
    {
        return $this->stored(Event::class)->where('public_id', (string) $answer->json('id'))->sole();
    }

    /**
     * Whether an answer of an event says it is posted to each place, by the place's id.
     *
     * @param  TestResponse<Response>  $answer  An answer of an event.
     * @return array<string, bool>
     */
    private function postedIn(TestResponse $answer): array
    {
        $posted = [];
        foreach ((array) $answer->json('listings') as $listing) {
            $posted[$listing['publisher']['id']] = $listing['posted'];
        }

        return $posted;
    }

    /**
     * Where each listing in an answer of an event stands, by the place's id.
     *
     * @param  TestResponse<Response>  $answer  An answer of an event.
     * @return array<string, string>
     */
    private function statusesIn(TestResponse $answer): array
    {
        $statuses = [];
        foreach ((array) $answer->json('listings') as $listing) {
            $statuses[$listing['publisher']['id']] = $listing['status'];
        }

        return $statuses;
    }

    /**
     * Some places in the order of their names.
     *
     * @param  list<InstalledPlugin>  $plugins  The places.
     * @return list<InstalledPlugin>
     */
    private function byName(array $plugins): array
    {
        usort($plugins, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));

        return $plugins;
    }

    /**
     * Run a listing's job once, as a worker would; a place that cannot take it now leaves it failed.
     *
     * @param  EventListing  $listing  The listing.
     */
    private function runJob(EventListing $listing): void
    {
        try {
            $this->actors->actingAs(FakeActorContext::job('queuedJob:postEventListing'), fn (): mixed => $this->app->call([new PostEventListing($listing->public_id), 'handle']));
        } catch (ListingNotPostedYet) {
        }
    }
}
