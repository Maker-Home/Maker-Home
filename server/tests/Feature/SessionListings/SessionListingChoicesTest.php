<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\RecurrenceFrequency;
use App\Jobs\SessionListings\PostSessionListing;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Services\SessionListings\SessionListingDestinations;
use App\Services\SessionListings\SessionPublisherDefaultRepository;
use App\Services\Sessions\SessionRepeats;
use App\Services\Sessions\SessionRepository;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SessionListings\ListingNotPostedYet;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Where a session is posted (docs/design.md EVT-13, EVT-38, EVT-15, EVT-1): a place's default by type of
 * session, which a choice on the session beats either way and a place left out follows; the choices of the
 * session a new one starts from; a repeat and a place that is no option refused; a place switched off after
 * publishing canceled there and posted afresh when switched back on; and the listings an admin reads of an
 * session, with each status, what to post by hand while one waits, the key that marked one posted to a reader
 * who may see keys, and a repeat answering its run's.
 */
final class SessionListingChoicesTest extends SessionListingsTestCase
{
    public function test_a_default_off_for_classes_keeps_a_new_class_off_that_place_and_leaves_a_session_of_an_event_on(): void
    {
        $publisher = $this->publisher();
        $this->defaults($publisher, false, true);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('Intro class', [$this->category], self::elsewhere(), $this->at(7), ['programId' => $program->id]);
        $general = $this->event();

        $this->announce(HookName::SessionPublished, $session);
        $this->announce(HookName::SessionPublished, $general);
        $this->work([$session, $general]);

        $this->assertSame(1, $this->callsOf($publisher, 'post'));
        $this->assertNotNull($this->listing($general, $publisher)->posted_at);
        $this->assertSame([false, null], [$this->listing($session, $publisher)->chosen_posted, $this->listing($session, $publisher)->posted_at]);
    }

    public function test_a_choice_on_the_event_beats_the_default_either_way(): void
    {
        $off = $this->publisher();
        $on = $this->publisher();
        $this->defaults($off, true, false);
        [, $admin] = $this->admin();

        $made = $this->create(['listingChoices' => [['publisherId' => $off->id->value, 'posted' => true], ['publisherId' => $on->id->value, 'posted' => false]]], $admin)->assertStatus(201);

        $this->assertEquals([$off->id->value => true, $on->id->value => false], $this->postedIn($made));
        $session = $this->sessionOf($made);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->publish($session));
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $this->assertSame([1, 0], [$this->callsOf($off, 'post'), $this->callsOf($on, 'post')]);
    }

    public function test_a_place_left_out_follows_its_default(): void
    {
        $chosen = $this->publisher();
        $left = $this->publisher();
        $this->defaults($left, true, false);
        [, $admin] = $this->admin();
        $made = $this->create(['listingChoices' => [['publisherId' => $left->id->value, 'posted' => true]]], $admin)->assertStatus(201);
        $path = '/api/v1/sessions/'.$made->json('id');

        $changed = $this->callOperationFromRead('PATCH', $path, ['listingChoices' => [['publisherId' => $chosen->id->value, 'posted' => false]]], $admin)->assertStatus(200);

        $this->assertEquals([$chosen->id->value => false, $left->id->value => false], $this->postedIn($changed), 'The choices are sent whole: the place left out follows its default.');
    }

    public function test_an_event_started_from_another_takes_its_choices(): void
    {
        $publisher = $this->publisher();
        [, $admin] = $this->admin();
        $first = $this->create(['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => false]]], $admin)->assertStatus(201);

        $second = $this->create(['fromSessionId' => $first->json('id')], $admin)->assertStatus(201);

        $this->assertSame([$publisher->id->value => false], $this->postedIn($second));
        $this->assertFalse($this->listing($this->sessionOf($second), $publisher)->chosen_posted);
    }

    public function test_a_repeat_takes_no_choice_of_its_own(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $repeats = $this->app->make(SessionRepeats::class)->repeat($session, RecurrenceFrequency::Weekly, 1, [], [], 2, null, allowDoubleBooking: true);
        $this->assertIsArray($repeats);
        [, $admin] = $this->admin();

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$repeats[0]->public_id, ['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => false]]], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.listingChoices', 'Posted with the first event of its run.');
    }

    public function test_a_place_that_is_no_option_of_the_event_is_refused(): void
    {
        $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $later = $this->publisher();
        [, $admin] = $this->admin();
        $before = $this->stored(Session::class)->count();

        $this->create(['listingChoices' => [['publisherId' => $this->unknownId()->value, 'posted' => true]]], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['listingChoices' => [['publisherId' => $later->id->value, 'posted' => true]]], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame($before, $this->stored(Session::class)->count(), 'Nothing is made.');
        $this->assertSame(0, $this->stored(SessionListing::class)->where('session_id', $session->id)->where('plugin_id', $later->recordId)->count(), 'A place taken into use after publishing is no option of the event.');
    }

    public function test_a_place_switched_off_after_publishing_is_canceled_there_and_switched_on_again_is_posted_afresh(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        [, $admin] = $this->admin();
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->callOperationFromRead('PATCH', $path, ['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => false]]], $admin)->assertStatus(200);
        $this->work([$session]);
        $this->assertSame(1, $this->callsOf($publisher, 'cancel'));
        $this->assertNotNull($this->listing($session, $publisher)->canceled_at);
        $off = $this->read($session, $admin);
        $this->assertSame([false, 'canceled'], [$off->json('listings.0.posted'), $off->json('listings.0.status')]);

        $this->callOperationFromRead('PATCH', $path, ['listingChoices' => [['publisherId' => $publisher->id->value, 'posted' => true]]], $admin)->assertStatus(200);
        $this->work([$session]);

        $this->assertSame(2, $this->callsOf($publisher, 'post'));
        $listing = $this->listing($session, $publisher);
        $this->assertSame([2, null], [$listing->round, $listing->canceled_at]);
        $this->assertStringStartsWith('scripted-'.$listing->public_id.'.2.post.', (string) $listing->external_reference, 'Posted afresh, in its new round.');
        $this->read($session, $admin)->assertJsonPath('listings.0.status', 'posted')->assertJsonPath('listings.0.posted', true);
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
        $session = $this->sessionOf($made);
        $this->assertSame(['notPosted'], array_values(array_unique(array_column((array) $made->json('listings'), 'status'))), 'Before publishing every place is not posted yet.');
        $this->assertSame(array_map(static fn (InstalledPlugin $plugin): string => $plugin->id->value, $this->byName([$sent, $byHand, $down, $off])), array_column(array_column((array) $made->json('listings'), 'publisher'), 'id'));

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->publish($session));
        $this->announce(HookName::SessionPublished, $session);
        $this->assertEquals([$sent->id->value => 'pending', $byHand->id->value => 'pending', $down->id->value => 'pending', $off->id->value => 'notPosted'], $this->statusesIn($this->read($session, $admin)));
        foreach ([$sent, $byHand, $down] as $plugin) {
            $this->runJob($this->listing($session, $plugin));
        }
        $read = $this->read($session, $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertEquals([$sent->id->value => 'posted', $byHand->id->value => 'waiting', $down->id->value => 'failed', $off->id->value => 'notPosted'], $this->statusesIn($read));
        foreach ((array) $read->json('listings') as $listing) {
            if ($listing['publisher']['id'] === $byHand->id->value) {
                $this->assertSame(['Intro to soldering', self::FRONTEND.'/sessions/'.$session->public_id], [$listing['prepared']['title'], $listing['prepared']['link']]);
                $this->assertSame('post', $listing['due']);
            } else {
                $this->assertNull($listing['prepared']);
            }
        }
        $this->app->make(SessionRepository::class)->cancel($session, 'The teacher is ill.');
        $this->announce(HookName::SessionCanceled, $session);
        $this->runJob($this->listing($session, $sent));
        $this->assertSame('canceled', $this->statusesIn($this->read($session, $admin))[$sent->id->value]);
    }

    public function test_the_key_that_marked_a_listing_posted_is_named_to_every_reader_of_the_listing(): void
    {
        $publisher = $this->publisher();
        $this->script->misbehave($publisher->name(), 'post', 'refuse');
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionEdit, Permission::EventsSessionView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/listings/'.$publisher->id->value.'/markPosted', [], KeysAlone::headers($made))->assertStatus(200);
        [, $admin] = $this->admin();
        [, $keys] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::SystemIntegrationKeyView]);

        $this->read($session, $admin)->assertJsonPath('listings.0.status', 'posted')->assertJsonPath('listings.0.postedByIntegrationKey.id', $made->key->public_id);
        $this->read($session, $keys)->assertJsonPath('listings.0.postedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_repeat_answers_its_runs_listings(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $repeats = $this->app->make(SessionRepeats::class)->repeat($session, RecurrenceFrequency::Weekly, 1, [], [], 2, null, allowDoubleBooking: true);
        $this->assertIsArray($repeats);
        [, $admin] = $this->admin();

        $repeat = $this->read($repeats[0], $admin);

        $this->assertSame($this->read($session, $admin)->json('listings'), $repeat->json('listings'));
        $this->assertSame([$publisher->id->value, 'pending', 'change'], [$repeat->json('listings.0.publisher.id'), $repeat->json('listings.0.status'), $repeat->json('listings.0.due')], 'The run\'s listing now names the repeat\'s date too.');
    }

    public function test_the_list_of_events_leaves_out_where_each_is_posted(): void
    {
        $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        [, $admin] = $this->admin();

        $listed = $this->callOperation('GET', '/api/v1/sessions?state=draft,published,private,canceled&limit=100', headers: $admin)->assertStatus(200);

        foreach ((array) $listed->json('items') as $item) {
            $this->assertArrayNotHasKey('listings', $item);
        }
        $this->assertCount(1, (array) $this->read($session, $admin)->json('listings'));
    }

    /**
     * Set a place's defaults, as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The place.
     * @param  bool  $class  Whether it posts a class.
     * @param  bool  $eventSession  Whether it posts a session of an event.
     */
    private function defaults(InstalledPlugin $plugin, bool $class, bool $eventSession): void
    {
        $place = $this->app->make(SessionListingDestinations::class)->ofRecord((int) $plugin->recordId);
        $this->assertNotNull($place);
        $this->actors->actingAs(FakeActorContext::person(), function () use ($place, $class, $eventSession): bool {
            $this->app->make(SessionPublisherDefaultRepository::class)->set($place, [ProgramType::ClassProgram->value => $class, ProgramType::EventProgram->value => $eventSession]);

            return true;
        });
    }

    /**
     * Make a session of a program of type event through the API, a draft for everyone, free.
     *
     * @param  array<string, mixed>  $body  Any more of its body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function create(array $body, array $headers): TestResponse
    {
        $program = $this->sessions->eventProgram('Intro to soldering', [$this->category], null, ['prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]);

        return $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->public_id.'/sessions', [
            'place' => ['type' => 'elsewhere', 'words' => 'The back room'],
            'startsAt' => self::iso($this->at(7)), 'endsAt' => self::iso($this->at(7, 20)),
            ...$body,
        ], [...$headers, 'Idempotency-Key' => 'event-'.$this->unknownId()->value]);
    }

    /**
     * Read a session as an admin reads it.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who reads.
     * @return TestResponse<Response>
     */
    private function read(Session $session, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers)->assertStatus(200);
    }

    /**
     * The session an answer names.
     *
     * @param  TestResponse<Response>  $response  An answer of a session.
     */
    private function sessionOf(TestResponse $response): Session
    {
        return $this->stored(Session::class)->where('public_id', (string) $response->json('id'))->sole();
    }

    /**
     * Whether an answer of a session says it is posted to each place, by the place's id.
     *
     * @param  TestResponse<Response>  $response  An answer of a session.
     * @return array<string, bool>
     */
    private function postedIn(TestResponse $response): array
    {
        $posted = [];
        foreach ((array) $response->json('listings') as $listing) {
            $posted[$listing['publisher']['id']] = $listing['posted'];
        }

        return $posted;
    }

    /**
     * Where each listing in an answer of a session stands, by the place's id.
     *
     * @param  TestResponse<Response>  $response  An answer of a session.
     * @return array<string, string>
     */
    private function statusesIn(TestResponse $response): array
    {
        $statuses = [];
        foreach ((array) $response->json('listings') as $listing) {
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
     * @param  SessionListing  $listing  The listing.
     */
    private function runJob(SessionListing $listing): void
    {
        try {
            $this->actors->actingAs(FakeActorContext::job('queuedJob:postSessionListing'), fn (): mixed => $this->app->call([new PostSessionListing($listing->public_id), 'handle']));
        } catch (ListingNotPostedYet) {
        }
    }
}
