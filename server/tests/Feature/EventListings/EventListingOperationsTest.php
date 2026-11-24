<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The operations of event listings (docs/design.md EVT-13, EVT-38, API-22, SEC-10): the places an event
 * can be posted to now, by name and paged, for a caller who may see every event; and marking a listing that
 * waits as posted by hand, by a caller who manages events, a person or an integration key, which the listing
 * records, with the key given only to a reader who may see keys. A repeat of the mark writes nothing, a
 * listing that does not wait is answered as it stands, and an event with no listing at the place is not
 * found. Each answer is marked not to be stored.
 */
final class EventListingOperationsTest extends EventListingsTestCase
{
    public function test_the_places_are_listed_by_name_and_paged(): void
    {
        $publisher = $this->publisher();
        [$transport] = $this->transport();
        $quiet = $this->folders->place(['abilities' => ['carriesChat', 'toSharedPlace'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $quiet = $this->given($quiet, PluginState::InUse);
        [, $headers] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $first = $this->callOperation('GET', '/api/v1/eventPublishers?limit=1', headers: $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $second = $this->callOperation('GET', '/api/v1/eventPublishers?limit=1&cursor='.$first->json('nextCursor'), headers: $headers)->assertStatus(200);

        $expected = [[$publisher->id->value, $publisher->name()], [$transport->id->value, $transport->name()]];
        usort($expected, static fn (array $one, array $other): int => strcmp($one[1], $other[1]));
        $listed = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertSame($expected, array_map(static fn (array $item): array => [$item['id'], $item['name']], $listed));
        $this->assertNull($second->json('nextCursor'));
        $this->assertNotContains($quiet->id->value, array_column($listed, 'id'), 'A transport with no place set on the post of an event is no place.');
    }

    public function test_the_places_are_refused_without_the_permission_and_to_a_token_of_another_scope(): void
    {
        [, $none] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $members = $this->personalToken([Permission::EventsEventView, Permission::EventsEventPublisherView], TokenScope::MembersRead);
        $events = $this->personalToken([Permission::EventsEventView, Permission::EventsEventPublisherView], TokenScope::EventsRead);

        $this->callOperation('GET', '/api/v1/eventPublishers', headers: $none)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/eventPublishers', headers: $members)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/eventPublishers', headers: $events)->assertStatus(200);
    }

    public function test_a_person_marks_a_waiting_listing_posted_once_and_the_listing_names_them(): void
    {
        $this->freezeTime();
        [$publisher, $event, $listing] = $this->waiting();
        [$admin, $headers] = $this->admin();

        $first = $this->markListing($event, $publisher, ['address' => 'https://listings.example.org/events/by-hand'], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $entries = DB::table('audit_entries')->where('record_public_id', $listing->public_id)->count();
        $second = $this->markListing($event, $publisher, [], $headers)->assertStatus(200);

        $marked = $this->listingIn($first, $publisher);
        $this->assertSame(['posted', null, 'https://listings.example.org/events/by-hand', $admin->public_id, null], [$marked['status'] ?? null, $marked['due'] ?? null, $marked['address'] ?? null, $marked['postedBy']['id'] ?? null, $marked['postedByIntegrationKeyId'] ?? null]);
        $this->assertSame($first->json(), $second->json(), 'The repeat answers the event as it stands.');
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $listing->public_id)->count(), 'The repeat writes nothing.');
        $stored = $this->stored(EventListing::class)->whereKey($listing->id)->sole();
        $this->assertSame([$admin->id, null], [$stored->posted_by_person_id, $stored->posted_by_integration_key_id]);
        $this->assertActor($listing, 'person', null, $admin);
    }

    public function test_a_key_marks_a_waiting_listing_posted_and_the_listing_names_the_key(): void
    {
        $this->freezeTime();
        [$publisher, $event, $listing] = $this->waiting();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $reader] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::SystemIntegrationKeyView]);

        $answer = $this->markListing($event, $publisher, [], KeysAlone::headers($made))->assertStatus(200);
        $this->assertSame(['posted', null], [$this->listingIn($answer, $publisher)['status'] ?? null, $this->listingIn($answer, $publisher)['postedByIntegrationKeyId'] ?? null], 'The key is given only to a reader who may see keys.');
        $read = $this->markListing($event, $publisher, [], $reader)->assertStatus(200);

        $this->assertSame($made->key->public_id, $this->listingIn($read, $publisher)['postedByIntegrationKeyId'] ?? null);
        $this->assertNull($this->listingIn($read, $publisher)['postedBy'] ?? null);
        $stored = $this->stored(EventListing::class)->whereKey($listing->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->posted_by_person_id, $stored->posted_by_integration_key_id]);
        $this->assertActor($listing, 'integrationKey', $made, null);
        KeyColumnChecks::assertHeld($this, $this->app, 'event_listings', $listing->id, 'posted', $this->people->person()->id);
    }

    public function test_a_personal_token_marks_it_as_its_person(): void
    {
        [$publisher, $event, $listing] = $this->waiting();
        $person = $this->withFactor();
        $headers = $this->personalToken([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit], TokenScope::Everything, $person);

        $this->assertSame('posted', $this->listingIn($this->markListing($event, $publisher, [], $headers)->assertStatus(200), $publisher)['status'] ?? null);

        $this->assertSame($person->id, $this->stored(EventListing::class)->whereKey($listing->id)->sole()->posted_by_person_id);
    }

    public function test_a_listing_that_does_not_wait_is_answered_as_it_stands_and_one_not_there_is_not_found(): void
    {
        $publisher = $this->publisher();
        $event = $this->event();
        $this->announce(HookName::EventPublished, $event);
        $this->work([$event]);
        $other = $this->event('Intro to sewing', publish: false);
        [, $headers] = $this->admin();
        $before = DB::table('audit_entries')->where('record_public_id', $this->listing($event, $publisher)->public_id)->count();

        $asItStands = $this->listingIn($this->markListing($event, $publisher, [], $headers)->assertStatus(200), $publisher);
        $this->assertSame(['posted', null], [$asItStands['status'] ?? null, $asItStands['postedBy'] ?? null]);
        $this->markListing($other, $publisher, [], $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/listings/'.$this->unknownId()->value.'/markPosted', [], $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($before, DB::table('audit_entries')->where('record_public_id', $this->listing($event, $publisher)->public_id)->count());
    }

    public function test_marking_is_refused_without_the_permission_and_to_a_token_that_only_reads_events(): void
    {
        [$publisher, $event, $listing] = $this->waiting();
        [, $viewer] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $reading = $this->personalToken([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit], TokenScope::EventsRead);
        $changing = $this->personalToken([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit], TokenScope::EventsChange);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->markListing($event, $publisher, [], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->markListing($event, $publisher, [], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->markListing($event, $publisher, [], $reading)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertNull($this->stored(EventListing::class)->whereKey($listing->id)->sole()->posted_at);
        $this->assertSame('posted', $this->listingIn($this->markListing($event, $publisher, [], $changing)->assertStatus(200), $publisher)['status'] ?? null);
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
     * A personal token of one scope, with the use of its person's roles where it is narrowed, of a person
     * with a second factor set up whose role gives some permissions.
     *
     * @param  list<Permission>  $permissions  What their role gives.
     * @param  TokenScope  $scope  The token's scope.
     * @param  ?Person  $person  Whose it is; a new person with a second factor when null.
     * @return array<string, string> The header that carries the token.
     */
    private function personalToken(array $permissions, TokenScope $scope, ?Person $person = null): array
    {
        $person ??= $this->withFactor();
        $made = $this->callers->withPersonalToken($person, $scope === TokenScope::Everything ? [$scope] : [$scope, TokenScope::RolePowers]);
        $this->give($person, $permissions);

        return $made['headers'];
    }

    /**
     * A person with a sign-in and an authenticator set up, so a role's powers are live for their token.
     */
    private function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * That the newest audit entry of a listing names who marked it.
     *
     * @param  EventListing  $listing  The listing.
     * @param  string  $type  The actor's type.
     * @param  ?MadeKey  $key  The key, for a key's act.
     * @param  ?Person  $person  The person, for a person's act.
     */
    private function assertActor(EventListing $listing, string $type, ?MadeKey $key, ?Person $person): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $listing->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$type, $key?->key->public_id, $person?->public_id], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
    }
}
