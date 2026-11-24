<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\People\Person;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key decides and reads a request to change a class (docs/design.md EVT-11, EVT-25, API-22,
 * AUD-1): a key given the permissions approves or declines one, and the request names the key and no
 * person, with the key as its audit entry's actor, and a key's approval is never read as a change made at
 * once. A repeat of the same press decides once. The key is given only to a reader who may see integration
 * keys. A key that reads every request reads one. A key without the permission is refused. A person's
 * decision names the person, and so does one by a personal token and one by the frontend's key beside a
 * person's token. Until the migration that keeps the key has run, a key is refused and a person's decision
 * is taken.
 */
final class KeyEventChangeRequestTest extends EventChangeRequestsTestCase
{
    use KeyActs;

    /** What deciding a request asks. */
    private const array DECIDING = [Permission::EventsEventChangeRequestApprove, Permission::EventsEventChangeRequestDecline, Permission::EventsEventChangeRequestView, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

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
        KeyColumnChecks::assertHeld($this, $this->app, 'event_change_requests', $stored->id, 'decided', $teacher->id);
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
        [, $seeing] = $this->signedIn([Permission::EventsEventChangeRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::EventsEventChangeRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperation('GET', '/api/v1/eventChangeRequests/'.$id, headers: $seeing)->assertStatus(200)->assertJsonPath('decidedByIntegrationKeyId', $made->key->public_id)->assertJsonMissingPath('decidedBy');
        $this->callOperation('GET', '/api/v1/eventChangeRequests/'.$id, headers: $unseeing)->assertStatus(200)->assertJsonMissingPath('decidedByIntegrationKeyId');
    }

    public function test_a_key_that_reads_every_request_reads_one_and_a_key_without_the_permission_is_refused(): void
    {
        $this->freezeTime();
        [$id] = $this->asked();
        $reader = KeysAlone::make($this->app, $this->people, [Permission::EventsEventChangeRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/eventChangeRequests/'.$id, headers: KeysAlone::headers($reader))->assertStatus(200)->assertJsonPath('id', $id)->assertJsonPath('state', 'pending');
        $this->callOperation('GET', '/api/v1/eventChangeRequests/'.$id, headers: KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->approve($id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->request($id)->decided_at, 'Nothing is decided.');
    }

    public function test_a_persons_decision_names_the_person_and_so_do_a_personal_token_and_the_frontends_key_beside_a_token(): void
    {
        $this->freezeTime();
        [$byAdmin] = $this->asked();
        [$byToken] = $this->asked();
        [$byFrontend] = $this->asked();
        [$admin, $as] = $this->signedIn(self::DECIDING);
        [$holder, $token] = $this->signedInWithPersonalToken(self::DECIDING, $this->personWithFactor());

        $this->decline($byAdmin, $as)->assertStatus(200);
        $this->decline($byToken, $token)->assertStatus(200);
        $this->decline($byFrontend, $this->besideFrontendKey($as))->assertStatus(200);

        $this->assertSame([$admin->id, null], [$this->request($byAdmin)->decided_by_person_id, $this->request($byAdmin)->decided_by_integration_key_id]);
        $this->assertSame([$holder->id, null], [$this->request($byToken)->decided_by_person_id, $this->request($byToken)->decided_by_integration_key_id]);
        $this->assertSame([$admin->id, null], [$this->request($byFrontend)->decided_by_person_id, $this->request($byFrontend)->decided_by_integration_key_id]);
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_decision_is_taken(): void
    {
        $this->freezeTime();
        [$first] = $this->asked();
        [$second] = $this->asked();
        $made = KeysAlone::make($this->app, $this->people, self::DECIDING);
        [$admin, $as] = $this->signedIn(self::DECIDING);

        $this->whileColumnPending('event_change_requests', 'decided_by_integration_key_id', function () use ($first, $second, $made, $as, $admin): void {
            $this->decline($first, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't decline requests to change classes with an integration key until the update finishes.");
            $this->decline($second, $as)->assertStatus(200);

            $this->assertNull($this->request($first)->decided_at);
            $this->assertSame($admin->id, $this->request($second)->decided_by_person_id);
        });
    }

    /**
     * A request to move a class with somebody signed up for it, asked by its instructor.
     *
     * @return array{0: string, 1: Person} The request's id and the instructor.
     */
    private function asked(): array
    {
        [$event, $teacher] = $this->taughtClass(10);
        $id = (string) $this->ask($event, $this->moveBody($event, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');

        return [$id, $teacher];
    }

    /**
     * A request as stored.
     *
     * @param  string  $id  Its public id.
     */
    private function request(string $id): EventChangeRequest
    {
        return $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole();
    }
}
