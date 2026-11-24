<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key removes a place from an event's waitlist (docs/design.md EVT-31, API-22, AUD-1): a key
 * given the permission removes any place as an admin does, and the place names the key and no person as who
 * ended it, with the key as its audit entry's actor. A repeat answers the place as it stands. A key without
 * the permission is refused and the place is left. A person's leave is unchanged and names the person, and so
 * does one by a personal token and one by the frontend's key beside a person's token. Until the migration
 * that keeps the key has run, a key is refused and a person's leave is taken.
 */
final class KeyLeaveEventWaitlistTest extends WaitlistTestCase
{
    public function test_a_key_removes_a_place_and_the_place_names_the_key_once(): void
    {
        $this->freezeTime();
        [$event] = $this->fullClass();
        $member = $this->member();
        $id = $this->joinAs($event, $member);
        $made = $this->key([Permission::EventsEventWaitlistEntryDelete]);
        $headers = KeysAlone::headers($made);

        $first = $this->leave($id, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('state', 'left');
        $second = $this->leave($id, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the place as it stands.');
        $entry = $this->entry($id);
        $this->assertSame([null, $made->key->id], [$entry->ended_by_person_id, $entry->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'event_waitlist_entries', $entry->id, 'ended', $member->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_leave_names_the_person(): void
    {
        $this->freezeTime();
        [$event] = $this->fullClass();
        $member = $this->member();
        $id = $this->joinAs($event, $member);
        $unable = $this->key([]);

        $this->leave($id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->entry($id)->ended_at, 'The place is left waiting.');
        [, $as] = $this->signedIn(person: $member);
        $this->leave($id, $as)->assertStatus(200)->assertJsonPath('state', 'left');

        $this->assertSame([$member->id, null], $this->enders($id));
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$event] = $this->fullClass();
        $member = $this->member();
        $other = $this->member();
        $first = $this->joinAs($event, $member);
        $second = $this->joinAs($event, $other);
        [, $token] = $this->signedInWithPersonalToken(person: $member);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [, $as] = $this->signedIn(person: $other);

        $this->leave($first, $token)->assertStatus(200);
        $this->leave($second, [...$as, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(200);

        $this->assertSame([$member->id, null], $this->enders($first), 'A personal token leaves as its person.');
        $this->assertSame([$other->id, null], $this->enders($second));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_leave_is_taken(): void
    {
        $this->freezeTime();
        [$event] = $this->fullClass();
        $member = $this->member();
        $other = $this->member();
        $first = $this->joinAs($event, $member);
        $second = $this->joinAs($event, $other);
        $made = $this->key([Permission::EventsEventWaitlistEntryDelete]);
        [, $as] = $this->signedIn(person: $other);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE event_waitlist_entries DROP COLUMN ended_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->leave($first, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't remove people from an event's waitlist with an integration key until the update finishes.");
            $this->leave($second, $as)->assertStatus(200)->assertJsonPath('state', 'left');

            $this->assertNull($this->entry($first)->ended_at);
            $this->assertSame($other->id, $this->entry($second)->ended_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }

    /**
     * Join an event's waitlist as a person signed in.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who joins.
     * @return string The place's id.
     */
    private function joinAs(Event $event, Person $person): string
    {
        [, $as] = $this->signedIn(person: $person);

        return (string) $this->join($event, [], $as)->assertStatus(201)->json('id');
    }

    /**
     * A key alone, given the permissions and the view of people.
     *
     * @param  list<Permission>  $permissions  What it may do beside seeing people.
     */
    private function key(array $permissions): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, [...$permissions, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Leave a place through the API.
     *
     * @param  string  $id  The place's id.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function leave(string $id, array $headers): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/eventWaitlistEntries/'.$id, headers: $headers);
    }

    /**
     * Who a place records as having ended it: the person and the key.
     *
     * @param  string  $id  The place's id.
     * @return array{0: ?int, 1: ?int}
     */
    private function enders(string $id): array
    {
        $entry = $this->entry($id);

        return [$entry->ended_by_person_id, $entry->ended_by_integration_key_id];
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
