<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * A person read whole is given only with the view of people or a relationship (docs/design.md R129, SEC-10,
 * REP-7, AUD-2), for a key given an answer's own permission and not the view of people: a record that
 * mentions a person is read by its own permission and names them by a reference; a whole person it would
 * hand back is refused, exactly as an id that names nothing is, and a write behind it is rolled back.
 */
final class PersonNamedWholeTest extends IntegrationKeysTestCase
{
    public function test_a_key_that_may_read_memberships_and_households_and_not_people_reads_them_naming_each_person(): void
    {
        $membership = $this->app->make(MembershipFixture::class)->inGoodStanding();
        ['household' => $household] = $this->app->make(MembershipFixture::class)->family();
        $key = $this->key(['members.referral.view', 'members.membership.view', 'members.freeMonthGrant.view']);

        $list = $this->callOperation('GET', '/api/v1/memberships?limit=1', headers: $this->withKey($key['key']))->assertStatus(200);
        $one = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $this->withKey($key['key']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/memberships/'.$this->ids->next()->value, headers: $this->withKey($key['key']))->assertStatus(404);
        $family = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $this->withKey($key['key']))->assertStatus(200);

        $this->assertCount(1, (array) $list->json('items'), 'A membership is read by its own permission.');
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $one->json('person')), 'Its holder is named, and nothing more of them is given.');
        $this->assertCount(3, (array) $family->json('people'));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $family->json('payer')));
    }

    public function test_a_key_that_may_create_people_and_not_see_names_is_refused_and_nobody_is_kept(): void
    {
        $key = $this->key(['members.person.create']);
        $name = 'Made '.$this->ids->next()->value;

        $this->callOperation('POST', '/api/v1/people', ['legalName' => $name], $this->withKey($key['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');

        $this->assertSame(0, DB::table('people')->where('display_name', $name)->count(), 'The write behind an answer not given is rolled back, so a retry makes nobody twice.');
        $this->assertSame(0, DB::table('audit_entries')->where('record_type', 'person')->where('actor_integration_key_id', $key['id'])->count());
    }

    public function test_a_key_that_may_create_people_and_see_names_is_answered_the_person_and_their_possible_duplicates(): void
    {
        $key = $this->key(['members.person.create', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
        $name = 'Made '.$this->ids->next()->value;
        $email = 'made-'.strtolower($this->ids->next()->value).'@example.org';
        $first = $this->callOperation('POST', '/api/v1/people', ['legalName' => $name, 'email' => $email], $this->withKey($key['key']))->assertStatus(201);

        $again = $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Another '.$name, 'email' => $email], $this->withKey($key['key']))->assertStatus(201);

        $this->assertSame([['id' => $first->json('person.id'), 'name' => $name]], ApiTestCase::withoutTags($again->json('possibleDuplicates')), 'The person with the same address is listed whole.');
    }

    /**
     * A key given these permissions, made by an admin who holds them.
     *
     * @param  list<string>  $permissions  The permission keys.
     * @return array{id: string, key: string}
     */
    private function key(array $permissions): array
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Members]), Permission::ReportsReportRunExportPersonalData]);

        return $this->makeKey($admin['headers'], $permissions, ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')]);
    }
}
