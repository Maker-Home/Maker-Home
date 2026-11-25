<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use Database\Fixtures\MembershipFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * A person is named in an answer whole or not at all (docs/design.md R129, SEC-10, REP-7, AUD-2), for
 * each answer that names a person beside its subject, with a key given the answer's own permission and
 * not the view of names: a record whose person it may not name is left out of a list, with no page and
 * no cursor left for it; a whole answer that would name them is refused, exactly as an id that names
 * nothing is, and a write behind it is rolled back; and the record of a key's export counts only the
 * people whose records left.
 */
final class PersonNamedWholeTest extends IntegrationKeysTestCase
{
    public function test_a_key_that_may_read_memberships_and_not_names_is_given_no_membership_and_no_export_is_recorded(): void
    {
        $membership = $this->app->make(MembershipFixture::class)->inGoodStanding();
        $key = $this->key(['members.referral.view', 'members.membership.view', 'members.freeMonthGrant.view']);

        $this->app->make(MembershipFixture::class)->inGoodStanding();
        $list = $this->callOperation('GET', '/api/v1/memberships?limit=1', headers: $this->withKey($key['key']))->assertStatus(200);
        $one = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $this->withKey($key['key']))->assertStatus(403)->assertJsonPath('error.permission', 'members.person.view');
        $missing = $this->callOperation('GET', '/api/v1/memberships/'.$this->ids->next()->value, headers: $this->withKey($key['key']))->assertStatus(403);

        $this->assertSame([], $list->json('items'));
        $this->assertNull($list->json('nextCursor'), 'No page is left for memberships whose holders the key may not name.');
        $this->assertSame($missing->getContent(), $one->getContent());
        $this->assertSame(0, $this->exports($key['id']), 'Nobody left, so nobody was exported.');
    }

    public function test_a_key_that_may_not_name_holders_is_answered_an_empty_page_without_reading_who_holds_them(): void
    {
        $this->app->make(MembershipFixture::class)->inGoodStanding();
        $key = $this->key(['members.referral.view', 'members.membership.view', 'members.freeMonthGrant.view']);
        $read = [];
        DB::listen(static function (QueryExecuted $query) use (&$read): void {
            $read[] = $query->sql;
        });

        $list = $this->callOperation('GET', '/api/v1/memberships', headers: $this->withKey($key['key']))->assertStatus(200);

        $this->assertSame([], $list->json('items'));
        $this->assertSame([], array_values(array_filter($read, static fn (string $sql): bool => str_contains($sql, 'from "people"') && str_contains($sql, '"memberships"'))), 'No relationship reaches a key, so no holder is read to be judged.');
    }

    public function test_a_key_that_may_read_households_and_not_names_finds_none(): void
    {
        ['household' => $household] = $this->app->make(MembershipFixture::class)->family();
        $key = $this->key(['members.membership.view', 'members.freeMonthGrant.view']);
        $named = $this->key(['members.membership.view', 'members.freeMonthGrant.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);

        $hidden = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $this->withKey($key['key']))->assertStatus(403)->assertJsonPath('error.permission', 'members.person.view');
        $missing = $this->callOperation('GET', '/api/v1/households/'.$this->ids->next()->value, headers: $this->withKey($key['key']))->assertStatus(403);
        $shown = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $this->withKey($named['key']))->assertStatus(200);

        $this->assertSame($missing->getContent(), $hidden->getContent());
        $this->assertCount(3, (array) $shown->json('people'));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $shown->json('payer')));
        $this->assertSame(0, $this->exports($key['id']));
        $this->assertSame(1, $this->exports($named['id']));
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

    /**
     * How many exports the trail records of a key.
     *
     * @param  string  $keyId  The key's id.
     */
    private function exports(string $keyId): int
    {
        return DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $keyId)->count();
    }
}
