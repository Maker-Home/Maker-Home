<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Models\People\Person;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The operations of session listings (docs/design.md EVT-13, EVT-38, API-22, SEC-10): the places a session
 * can be posted to now, by name and paged, for a caller who may see every session; and marking a listing that
 * waits as posted by hand, by a caller who manages sessions, a person or an integration key, which the listing
 * records, with the key given only to a reader who may see keys. A repeat of the mark writes nothing, a
 * listing that does not wait is answered as it stands, and a session with no listing at the place is not
 * found. Each answer is marked not to be stored.
 */
final class SessionListingOperationsTest extends SessionListingsTestCase
{
    public function test_the_places_are_listed_by_name_and_paged(): void
    {
        $publisher = $this->publisher();
        [$transport] = $this->transport();
        $quiet = $this->folders->place(['abilities' => ['carriesChat', 'postsToDestinations'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $quiet = $this->given($quiet, PluginState::InUse);
        [, $headers] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $first = $this->callOperation('GET', '/api/v1/sessionPublishers?limit=1', headers: $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $second = $this->callOperation('GET', '/api/v1/sessionPublishers?limit=1&cursor='.$first->json('nextCursor'), headers: $headers)->assertStatus(200);

        $expected = [[$publisher->id->value, $publisher->name()], [$transport->id->value, $transport->name()]];
        usort($expected, static fn (array $one, array $other): int => strcmp($one[1], $other[1]));
        $listed = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertSame($expected, array_map(static fn (array $item): array => [$item['id'], $item['name']], $listed));
        $this->assertNull($second->json('nextCursor'));
        $this->assertNotContains($quiet->id->value, array_column($listed, 'id'), 'A transport with no place set on the post of an event is no place.');
    }

    public function test_the_places_are_refused_without_the_permission_and_to_a_token_of_another_scope(): void
    {
        [, $none] = $this->signedIn([Permission::MembersPersonView]);
        $members = $this->personalToken([Permission::EventsSessionView, Permission::EventsSessionPublisherView], TokenScope::MembersRead);
        $sessions = $this->personalToken([Permission::EventsSessionView, Permission::EventsSessionPublisherView], TokenScope::EventsRead);

        $this->callOperation('GET', '/api/v1/sessionPublishers', headers: $none)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/sessionPublishers', headers: $members)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/sessionPublishers', headers: $sessions)->assertStatus(200);
    }

    public function test_a_person_marks_a_waiting_listing_posted_once_and_the_listing_names_them(): void
    {
        $this->freezeTime();
        [$publisher, $session, $listing] = $this->waiting();
        [$admin, $headers] = $this->admin();

        $first = $this->markListing($session, $publisher, ['url' => 'https://listings.example.org/sessions/by-hand'], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $entries = DB::table('audit_entries')->where('record_public_id', $listing->public_id)->count();
        $second = $this->markListing($session, $publisher, [], $headers)->assertStatus(200);

        $marked = $this->listingIn($first, $publisher);
        $this->assertSame(['posted', null, 'https://listings.example.org/sessions/by-hand', $admin->public_id, null], [$marked['status'] ?? null, $marked['due'] ?? null, $marked['url'] ?? null, $marked['postedBy']['id'] ?? null, $marked['postedByIntegrationKey'] ?? null]);
        $this->assertSame($first->json(), $second->json(), 'The repeat answers the event as it stands.');
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $listing->public_id)->count(), 'The repeat writes nothing.');
        $stored = $this->stored(SessionListing::class)->whereKey($listing->id)->sole();
        $this->assertSame([$admin->id, null], [$stored->posted_by_person_id, $stored->posted_by_integration_key_id]);
        $this->assertActor($listing, 'person', null, $admin);
    }

    public function test_a_key_marks_a_waiting_listing_posted_and_the_listing_names_the_key(): void
    {
        $this->freezeTime();
        [$publisher, $session, $listing] = $this->waiting();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        [, $reader] = $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::SystemIntegrationKeyView]);

        $answer = $this->markListing($session, $publisher, [], KeysAlone::headers($made))->assertStatus(200);
        $this->assertSame(['posted', $made->key->public_id], [$this->listingIn($answer, $publisher)['status'] ?? null, $this->listingIn($answer, $publisher)['postedByIntegrationKey']['id'] ?? null], 'The key is named to every reader of the listing, the key itself among them.');
        $read = $this->markListing($session, $publisher, [], $reader)->assertStatus(200);

        $this->assertSame($made->key->public_id, $this->listingIn($read, $publisher)['postedByIntegrationKey']['id'] ?? null);
        $this->assertNull($this->listingIn($read, $publisher)['postedBy'] ?? null);
        $stored = $this->stored(SessionListing::class)->whereKey($listing->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->posted_by_person_id, $stored->posted_by_integration_key_id]);
        $this->assertActor($listing, 'integrationKey', $made, null);
        KeyColumnChecks::assertHeld($this, $this->app, 'session_listings', $listing->id, 'posted', $this->people->person()->id);
    }

    public function test_a_personal_token_marks_it_as_its_person(): void
    {
        [$publisher, $session, $listing] = $this->waiting();
        $person = $this->withFactor();
        $headers = $this->personalToken([Permission::EventsSessionEdit, Permission::EventsSessionView], TokenScope::Everything, $person);

        $this->assertSame('posted', $this->listingIn($this->markListing($session, $publisher, [], $headers)->assertStatus(200), $publisher)['status'] ?? null);

        $this->assertSame($person->id, $this->stored(SessionListing::class)->whereKey($listing->id)->sole()->posted_by_person_id);
    }

    public function test_a_listing_that_does_not_wait_is_answered_as_it_stands_and_one_not_there_is_not_found(): void
    {
        $publisher = $this->publisher();
        $session = $this->event();
        $this->announce(HookName::SessionPublished, $session);
        $this->work([$session]);
        $other = $this->event('Intro to sewing', publish: false);
        [, $headers] = $this->admin();
        $before = DB::table('audit_entries')->where('record_public_id', $this->listing($session, $publisher)->public_id)->count();

        $asItStands = $this->listingIn($this->markListing($session, $publisher, [], $headers)->assertStatus(200), $publisher);
        $this->assertSame(['posted', null], [$asItStands['status'] ?? null, $asItStands['postedBy'] ?? null]);
        $this->markListing($other, $publisher, [], $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/listings/'.$this->unknownId()->value.'/markPosted', [], $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($before, DB::table('audit_entries')->where('record_public_id', $this->listing($session, $publisher)->public_id)->count());
    }

    public function test_marking_is_refused_without_the_permission_and_to_a_token_that_only_reads_events(): void
    {
        [$publisher, $session, $listing] = $this->waiting();
        [, $viewer] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $reading = $this->personalToken([Permission::EventsSessionEdit, Permission::EventsSessionView], TokenScope::EventsRead);
        $changing = $this->personalToken([Permission::EventsSessionEdit, Permission::EventsSessionView], TokenScope::EventsChange);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $this->markListing($session, $publisher, [], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->markListing($session, $publisher, [], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->markListing($session, $publisher, [], $reading)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertNull($this->stored(SessionListing::class)->whereKey($listing->id)->sole()->posted_at);
        $this->assertSame('posted', $this->listingIn($this->markListing($session, $publisher, [], $changing)->assertStatus(200), $publisher)['status'] ?? null);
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
        $this->grantPermissionsTo($person, $permissions);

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
     * @param  SessionListing  $listing  The listing.
     * @param  string  $type  The actor's type.
     * @param  ?MadeKey  $key  The key, for a key's act.
     * @param  ?Person  $person  The person, for a person's act.
     */
    private function assertActor(SessionListing $listing, string $type, ?MadeKey $key, ?Person $person): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $listing->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$type, $key?->key->public_id, $person?->public_id], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
    }
}
