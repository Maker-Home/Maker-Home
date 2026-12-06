<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\ClassRequests\ClassRequestNotices;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key closes a class request (docs/design.md EVT-17, API-22, AUD-1): a key given the
 * permission closes any request as an admin does, with a reason its person is told, and the request names the
 * key and no person as who ended it, with the key as its audit entry's actor. A repeat answers the request as
 * it stands. A key without the permission is refused and the request stays open. A person's withdrawal and an
 * admin's close are unchanged and name the person.
 */
final class KeyWithdrawClassRequestTest extends ClassRequestsTestCase
{
    /** What a key holds to close any request and read it. */
    private const array CLOSES = [Permission::EventsClassRequestView, Permission::EventsClassRequestDelete, Permission::EventsClassRequestEdit, Permission::MembersPersonView];

    public function test_a_key_closes_a_request_with_a_reason_its_person_is_told_and_the_request_names_the_key_once(): void
    {
        $this->freezeTime();
        [$person, $as] = $this->signedIn();
        $id = $this->asked($person, $as);
        $made = KeysAlone::make($this->app, $this->people, self::CLOSES);
        $headers = KeysAlone::headers($made);

        $first = $this->withdraw($id, $headers, 'We have no room for it.')->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('status', 'closed');
        $second = $this->withdraw($id, $headers, 'We have no room for it.')->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the request as it stands.');
        $this->assertSame([null, $made->key->id], $this->enders($id));
        $this->assertSame('We have no room for it.', $this->request($id)->end_reason);
        $this->assertSame(1, $this->sendNotices());
        $this->assertCount(1, $this->noticesTo(ClassRequestNotices::CLOSED, $person), 'Its person is told.');
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'class_requests', $this->request($id)->id, 'ended', $person->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_withdrawal_names_the_person(): void
    {
        $this->freezeTime();
        [$person, $as] = $this->signedIn();
        $id = $this->asked($person, $as);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsClassRequestView, Permission::MembersPersonView]);

        $this->withdraw($id, KeysAlone::headers($unable), 'No.')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->request($id)->ended_at, 'The request stays open.');
        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');

        $this->assertSame([$person->id, null], $this->enders($id));
    }

    /**
     * A request for a course of its own that a person asks for.
     *
     * @param  Person  $person  Who asks.
     * @param  array<string, string>  $as  Their headers.
     * @return string The request's id.
     */
    private function asked(Person $person, array $as): string
    {
        return (string) $this->ask($person, ['courseId' => $this->course()->id], $as)->assertStatus(201)->json('id');
    }

    /**
     * Withdraw or close a request through the API.
     *
     * @param  string  $id  The request's id.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?string  $reason  An admin's or a key's reason; null for a person's own.
     * @return TestResponse<Response>
     */
    private function withdraw(string $id, array $headers, ?string $reason = null): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/classRequests/'.$id.($reason === null ? '' : '?reason='.rawurlencode($reason)), headers: $headers);
    }

    /**
     * Who a request records as having ended it: the person and the key.
     *
     * @param  string  $id  The request's id.
     * @return array{0: ?int, 1: ?int}
     */
    private function enders(string $id): array
    {
        $stored = $this->request($id);

        return [$stored->ended_by_person_id, $stored->ended_by_integration_key_id];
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
