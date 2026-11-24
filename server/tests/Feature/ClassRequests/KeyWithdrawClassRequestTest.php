<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\ClassRequests\ClassRequestNotices;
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
 * An integration key closes a class request (docs/design.md EVT-17, API-22, AUD-1): a key given the
 * permission closes any request as an admin does, with a reason its person is told, and the request names
 * the key and no person as who ended it, with the key as its audit entry's actor. A repeat answers the
 * request as it stands. A key without the permission is refused and the request stays open. A person's
 * withdrawal and an admin's close are unchanged and name the person, and so does one by a personal token and
 * one by the frontend's key beside a person's token. Until the migration that keeps the key has run, a key
 * is refused and a person's withdrawal is taken.
 */
final class KeyWithdrawClassRequestTest extends ClassRequestsTestCase
{
    /** What a key holds to close any request and read it. */
    private const array CLOSES = [Permission::EventsClassRequestView, Permission::EventsClassRequestDelete, Permission::EventsClassRequestEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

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
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsClassRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->withdraw($id, KeysAlone::headers($unable), 'No.')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->request($id)->ended_at, 'The request stays open.');
        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');

        $this->assertSame([$person->id, null], $this->enders($id));
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$person, $as] = $this->signedIn();
        $first = $this->asked($person, $as);
        [$other, $asOther] = $this->signedIn();
        $second = $this->asked($other, $asOther);
        [, $token] = $this->signedInWithPersonalToken(person: $person);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$admin, $asAdmin] = $this->eventsAdmin();

        $this->withdraw($first, $token)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->withdraw($second, [...$asAdmin, 'MH-Integration-Key' => $given->frontendKey], 'Not this season.')->assertStatus(200)->assertJsonPath('status', 'closed');

        $this->assertSame([$person->id, null], $this->enders($first), 'A personal token withdraws as its person.');
        $this->assertSame([$admin->id, null], $this->enders($second));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_withdrawal_is_taken(): void
    {
        $this->freezeTime();
        [$person, $as] = $this->signedIn();
        $first = $this->asked($person, $as);
        $second = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->assertStatus(201)->json('id');
        $made = KeysAlone::make($this->app, $this->people, self::CLOSES);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE class_requests DROP COLUMN ended_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->withdraw($first, KeysAlone::headers($made), 'No room.')->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't close class requests with an integration key until the update finishes.");
            $this->withdraw($second, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');

            $this->assertNull($this->request($first)->ended_at);
            $this->assertSame($person->id, $this->request($second)->ended_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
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
