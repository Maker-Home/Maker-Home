<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key decides and reads a request to change a class (docs/design.md EVT-11, EVT-25, API-22,
 * AUD-1): a key given the permissions approves or declines one, and the request names the key and no person,
 * with the key as its audit entry's actor, and a key's approval is never read as a change made at once. A
 * repeat of the same press decides once. The key is given only to a reader who may see integration keys. A
 * key that reads every request reads one. A key without the permission is refused.
 */
final class KeySessionChangeRequestTest extends SessionChangeRequestsTestCase
{
    use KeyActs;

    /** What deciding a request asks. */
    private const array DECIDING = [Permission::EventsSessionChangeRequestApprove, Permission::EventsSessionChangeRequestDecline, Permission::EventsSessionChangeRequestView, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_a_key_approves_a_request_once_in_its_own_name_and_it_is_not_read_as_made_at_once(): void
    {
        $this->freezeTime();
        [$id, $teacher] = $this->asked();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        $headers = KeysAlone::headers($made);

        $first = $this->approve($id, $headers)->assertStatus(200)->assertJsonPath('state', 'approved')->assertJsonPath('automatic', false);
        $second = $this->approve($id, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->request($id);
        $this->assertSame([null, $made->key->id], [$stored->decided_by_person_id, $stored->decided_by_integration_key_id]);
        $this->assertFalse($stored->automatic());
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'session_change_requests', $stored->id, 'decided', $teacher->id);
    }

    public function test_a_key_declines_a_request_and_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $this->freezeTime();
        [$id] = $this->asked();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);

        $this->decline($id, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('state', 'declined');

        $stored = $this->request($id);
        $this->assertSame([null, $made->key->id], [$stored->decided_by_person_id, $stored->decided_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        [, $seeing] = $this->signedIn([Permission::EventsSessionChangeRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::EventsSessionChangeRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$id, headers: $seeing)->assertStatus(200)->assertJsonPath('decidedByIntegrationKey.id', $made->key->public_id)->assertJsonMissingPath('decidedBy');
        $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$id, headers: $unseeing)->assertStatus(200)->assertJsonPath('decidedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_that_reads_every_request_reads_one_and_a_key_without_the_permission_is_refused(): void
    {
        $this->freezeTime();
        [$id] = $this->asked();
        $reader = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionChangeRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$id, headers: KeysAlone::headers($reader))->assertStatus(200)->assertJsonPath('id', $id)->assertJsonPath('state', 'pending');
        $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$id, headers: KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->approve($id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->request($id)->decided_at, 'Nothing is decided.');
    }

    /**
     * A request to move a class with somebody signed up for it, asked by its instructor.
     *
     * @return array{0: string, 1: Person} The request's id and the instructor.
     */
    private function asked(): array
    {
        [$session, $teacher] = $this->taughtClass(10);
        $id = (string) $this->ask($session, $this->moveBody($session, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');

        return [$id, $teacher];
    }

    /**
     * A request as stored.
     *
     * @param  string  $id  Its public id.
     */
    private function request(string $id): SessionChangeRequest
    {
        return $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole();
    }
}
