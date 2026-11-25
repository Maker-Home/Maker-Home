<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Whose app data a call reaches (docs/design.md API-27, PRM-12, PRM-15, API-24, SEC-10): one rule binds
 * every caller. A call reaches the data of the person it acts as, and, where it comes through an app,
 * that app's alone. A person's token through an app reads and changes that app's object, with or without
 * the frontend's key beside it; a personal token, which comes through no app, reaches its person's object
 * of any app, and a narrowed one as its choice allows. No role gives the permission, so an admin with every
 * role, a guardian and any other person are answered as for an id that names nobody, and a key alone, a
 * general one, a hardware's or a frontend's, is refused for the missing permission as every caller without
 * it is. A link's token is outside the operations' scope. An app that is not registered, one removed, the
 * one personal tokens are issued through and another app than the one the call comes through are each
 * refused as not permitted, word for word alike, since nobody holds a person's app data for every record.
 */
final class AppDataCallersTest extends AppDataTestCase
{
    public function test_a_person_through_an_app_reads_and_changes_that_apps_object_and_no_other(): void
    {
        [$person, $as, $client] = $this->throughApp();
        [, , $other] = $this->throughApp();

        $empty = $this->read($person, $client, $as)->assertStatus(200)->assertJsonPath('personId', $person->public_id)
            ->assertJsonPath('client.id', $client->public_id)->assertJsonPath('client.name', $client->name);
        $this->assertStringContainsString('"data":{}', (string) $empty->getContent(), 'Nothing kept is an empty object.');
        $this->change($person, $client, ['tours' => ['bar' => 1]], $as)->assertStatus(200)->assertJsonPath('data.tours.bar', 1);
        $this->read($person, $client, $as)->assertStatus(200)->assertJsonPath('data.tours.bar', 1);

        $unknown = $this->read($person, $this->ids()->value, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknownChange = $this->change($person, $this->ids()->value, ['a' => 2], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($unknown->getContent(), $this->read($person, $other, $as)->assertStatus(403)->getContent(), 'Another app is answered as an app that does not exist.');
        $this->assertSame($unknownChange->getContent(), $this->change($person, $other, ['tours' => ['bar' => 1]], $as)->assertStatus(403)->getContent());
        $this->assertSame(1, $this->keptAbout($person), 'Nothing was kept for the other app.');
    }

    public function test_the_frontends_key_beside_a_persons_token_reaches_that_persons_object_of_its_app(): void
    {
        [$person, $as, $client] = $this->throughApp();
        [, $beside] = $this->besideFrontendKey([]);
        $headers = [...$as, 'MH-Integration-Key' => $beside['MH-Integration-Key']];

        $this->change($person, $client, ['practiceDone' => true], $headers)->assertStatus(200)->assertJsonPath('data.practiceDone', true);
        $this->read($person, $client, $headers)->assertStatus(200)->assertJsonPath('data.practiceDone', true);
    }

    public function test_a_personal_token_reaches_its_persons_object_of_any_app_and_a_narrowed_one_as_its_choice_allows(): void
    {
        [$person, , $first] = $this->throughApp();
        [, , $second] = $this->throughApp();
        $token = $this->callers->withPersonalToken($person)['headers'];
        $reads = $this->callers->withPersonalToken($person, [TokenScope::MembersRead])['headers'];
        $changes = $this->callers->withPersonalToken($person, [TokenScope::MembersChange])['headers'];
        $elsewhere = $this->callers->withPersonalToken($person, [TokenScope::EventsChange])['headers'];

        $this->change($person, $first, ['a' => 1], $token)->assertStatus(200);
        $this->change($person, $second, ['b' => 2], $token)->assertStatus(200);
        $this->read($person, $first, $reads)->assertStatus(200)->assertJsonPath('data.a', 1);
        $this->change($person, $first, ['a' => 3], $reads)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->change($person, $second, ['b' => 4], $changes)->assertStatus(200)->assertJsonPath('data.b', 4);
        $this->read($person, $first, $elsewhere)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $this->read($person, $first, $token)->assertStatus(200)->assertJsonPath('data.a', 1);
        $this->read($person, $second, $token)->assertStatus(200)->assertJsonPath('data.b', 4);
    }

    public function test_an_unknown_a_removed_and_the_hidden_app_are_each_refused_alike(): void
    {
        [$person] = $this->throughApp();
        [, , $removed] = $this->throughApp();
        $token = $this->callers->withPersonalToken($person)['headers'];
        $this->change($person, $removed, ['a' => 1], $token)->assertStatus(200);
        $this->app->make(ClientService::class)->remove($removed);
        $hidden = $this->app->make(ClientService::class)->personalAccessClient();

        $unknown = $this->read($person, $this->ids()->value, $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknownChange = $this->change($person, $this->ids()->value, ['a' => 2], $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        foreach (['removed' => $removed, 'hidden' => $hidden] as $which => $client) {
            $this->assertSame($unknown->getContent(), $this->read($person, $client, $token)->assertStatus(403)->getContent(), "The {$which} app is not told apart.");
            $this->assertSame($unknownChange->getContent(), $this->change($person, $client, ['a' => 2], $token)->assertStatus(403)->getContent(), "The {$which} app is not told apart.");
        }
        $this->assertSame(0, $this->keptAbout($person));
    }

    public function test_nobody_but_the_person_reaches_their_object_an_admin_with_every_role_and_a_guardian_included(): void
    {
        [$person, $own, $client] = $this->throughApp();
        $this->change($person, $client, ['a' => 1], $own)->assertStatus(200);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor();
        [$admin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        // Personal tokens come through no app, so only the person decides.
        $calls = [
            'another person' => [$this->callers->withPersonalToken()['headers'], $person],
            'an admin with every role' => [$this->callers->withPersonalToken($admin)['headers'], $person],
            'a guardian' => [$this->callers->withPersonalToken($guardian)['headers'], $child],
        ];

        foreach ($calls as $who => [$as, $of]) {
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->ids()->value.'/appData/'.$client->public_id, headers: $as)->assertStatus(403);
            $unknownChange = $this->callOperation('PATCH', '/api/v1/people/'.$this->ids()->value.'/appData/'.$client->public_id, ['data' => ['a' => 2]], $as)->assertStatus(403);
            $this->assertSame($unknown->getContent(), $this->read($of, $client, $as)->assertStatus(403)->getContent(), "{$who} is answered as for an id that names nobody.");
            $this->assertSame($unknownChange->getContent(), $this->change($of, $client, ['a' => 2], $as)->assertStatus(403)->getContent(), "{$who} is answered as for an id that names nobody.");
        }
        $this->read($person, $client, $own)->assertStatus(200)->assertJsonPath('data.a', 1);
        $this->assertSame(0, $this->keptAbout($child));
    }

    public function test_every_key_alone_is_refused_for_the_missing_permission_a_links_token_by_its_scope_and_no_credential_as_such(): void
    {
        [$person, , $client] = $this->throughApp();
        $general = KeysAlone::headers($this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit]));
        [, $frontend] = $this->besideFrontendKey([]);
        $keys = ['a general key' => $general, 'a frontend\'s key' => ['MH-Integration-Key' => $frontend['MH-Integration-Key']], 'a hardware\'s key' => $this->hardwareKey()];

        foreach ($keys as $which => $headers) {
            $this->read($person, $client, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.appData.mine.view');
            $this->change($person, $client, ['a' => 1], $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $link = $this->linkToken($person);
        $this->read($person, $client, $link)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->change($person, $client, ['a' => 1], $link)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->read($person, $client, [])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertSame(0, $this->keptAbout($person));
    }

    /**
     * A new id that names nothing.
     */
    private function ids(): PublicId
    {
        return $this->app->make(PublicIdGenerator::class)->next();
    }

    /**
     * The header of a hardware's key: a reader added by an admin and set up with a key tied to it, given
     * the reader's preset, called from an address of the building's network, as this test's own calls are
     * made to be.
     *
     * @return array<string, string>
     */
    private function hardwareKey(): array
    {
        $this->settings->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, ['127.0.0.0/8', '::1', '2001:db8:68::/48']);
        [$person, $admin] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration]);
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.bin2hex(random_bytes(4)), 'type' => 'reader'], $admin)->assertStatus(201);

        return ['MH-Integration-Key' => DeviceKeys::make($this->app, (new Hardware)->newQuery()->where('public_id', (string) $added->json('id'))->sole(), $person->publicId())->text->text()];
    }

    /**
     * The header of a single-purpose link's token whose subject is the person, as a recovery case's link
     * would name them.
     *
     * @param  Person  $person  The person the link names.
     * @return array<string, string>
     */
    private function linkToken(Person $person): array
    {
        $this->app->instance(LinkSubjects::class, new LinkSubjects);
        $this->app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => $id === $person->public_id ? new LinkSubject($person, $person) : null);
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::PayOverdue, $person->public_id);
        $this->assertIsString($secret);

        return ['Authorization' => 'Bearer '.$this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)->json('token')];
    }
}
