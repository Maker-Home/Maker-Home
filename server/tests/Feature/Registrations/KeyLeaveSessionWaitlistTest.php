<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key removes a place from a session's waitlist (docs/design.md EVT-31, API-22, AUD-1): a key
 * given the permission removes any place as an admin does, and the place names the key and no person as who
 * ended it, with the key as its audit entry's actor. A repeat answers the place as it stands.
 */
final class KeyLeaveSessionWaitlistTest extends WaitlistTestCase
{
    public function test_a_key_removes_a_place_and_the_place_names_the_key_once(): void
    {
        $this->freezeTime();
        [$session] = $this->fullClass();
        $member = $this->member();
        $id = $this->joinAs($session, $member);
        $made = $this->key([Permission::EventsSessionWaitlistEntryDelete]);
        $headers = KeysAlone::headers($made);

        $first = $this->leave($id, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('state', 'left');
        $second = $this->leave($id, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the place as it stands.');
        $entry = $this->entry($id);
        $this->assertSame([null, $made->key->id], [$entry->ended_by_person_id, $entry->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'session_waitlist_entries', $entry->id, 'ended', $member->id);
    }

    /**
     * Join a session's waitlist as a person signed in.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who joins.
     * @return string The place's id.
     */
    private function joinAs(Session $session, Person $person): string
    {
        [, $as] = $this->signedIn(person: $person);

        return (string) $this->join($session, [], $as)->assertStatus(201)->json('id');
    }

    /**
     * A key alone, given the permissions and the view of people.
     *
     * @param  list<Permission>  $permissions  What it may do beside seeing people.
     */
    private function key(array $permissions): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, [...$permissions, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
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
        return $this->callOperationFromRead('DELETE', '/api/v1/sessionWaitlistEntries/'.$id, headers: $headers);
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
