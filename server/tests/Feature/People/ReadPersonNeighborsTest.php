<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\HidingPermissionAnswer;
use Tests\Support\Api\RecordingKeyVerifier;
use Tests\Support\Permissions\FixedKeyPermissions;

/**
 * readPersonNeighbors (docs/design.md ADM-1, R526, SEC-10, SEC-48): a person's place in a list of people,
 * under the list's own words, filters and order. The people on either side are those beside them on the
 * list's own pages, for each order and both ways; a person worked out of the list keeps their place; a
 * list kept to one standing answers its neighbors and no place; and the call is refused as the list is.
 */
final class ReadPersonNeighborsTest extends PeopleOperationsTestCase
{
    public function test_the_people_on_either_side_are_those_beside_them_on_the_lists_own_pages_for_each_order(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        foreach (['Cy', 'Ab', 'Bo', 'Ab', 'Di'] as $first) {
            $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$first} {$word}"));
        }
        $search = 'search='.urlencode($word);

        foreach (['displayName', '-displayName', 'legalName', '-legalName', 'createdAt', '-createdAt'] as $sort) {
            $listed = $this->listedIds("/api/v1/people?{$search}&sort={$sort}", $as);
            $this->assertCount(5, $listed, $sort);
            foreach ($listed as $place => $id) {
                $placed = $this->callOperation('GET', "/api/v1/people/{$id}/neighbors?{$search}&sort={$sort}", headers: $as)->assertStatus(200);

                $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "{$sort}: before the person at {$place}.");
                $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "{$sort}: after the person at {$place}.");
                $this->assertSame([$place + 1, 5, false, true], [$placed->json('place'), $placed->json('total'), $placed->json('totalIsMore'), $placed->json('inList')], $sort);
            }
        }
        $first = $this->listedIds("/api/v1/people?{$search}", $as);
        $named = $this->callOperation('GET', "/api/v1/people/{$first[1]}/neighbors?{$search}", headers: $as);
        $this->assertSame('Ab '.$word, $named->json('previous.name'), 'A neighbor carries its name as the list shows it.');
        $this->assertNull($this->callOperation('GET', "/api/v1/people/{$first[0]}/neighbors?{$search}", headers: $as)->json('previous'), 'The first has none before.');
        $this->assertNull($this->callOperation('GET', "/api/v1/people/{$first[4]}/neighbors?{$search}", headers: $as)->json('next'), 'The last has none after.');
    }

    public function test_a_person_worked_out_of_the_list_keeps_their_place_and_is_said_to_have_left(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        [$first, $second, $third] = array_map(fn (string $name): Person => $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$name} {$word}")), ['Ann', 'Ben', 'Cal']);
        $this->asSomeone(fn (): Suspension|Refusal => $this->app->make(Suspensions::class)->suspend($second, 'For the test.', ActedBy::person($first)));
        $query = 'search='.urlencode($word).'&suspended=false';

        $left = $this->callOperation('GET', "/api/v1/people/{$second->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);
        $before = $this->callOperation('GET', "/api/v1/people/{$first->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);

        $this->assertSame([$first->public_id, $third->public_id], [$left->json('previous.id'), $left->json('next.id')]);
        $this->assertSame([false, null, 2], [$left->json('inList'), $left->json('place'), $left->json('total')]);
        $this->assertSame($third->public_id, $before->json('next.id'), 'Next from the one before is the next still in the list.');
    }

    public function test_the_people_of_one_standing_answer_their_neighbors_and_no_place(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        [$good, $none, $alsoGood] = array_map(fn (string $name): Person => $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$name} {$word}")), ['Ann', 'Ben', 'Cal']);
        $this->asSomeone(function () use ($good, $alsoGood): void {
            $memberships = $this->app->make(MembershipFixture::class);
            $plan = $memberships->plan();
            $memberships->inGoodStanding($plan, $good);
            $memberships->inGoodStanding($plan, $alsoGood);
        });
        $query = 'search='.urlencode($word).'&standing=good';

        $placed = $this->callOperation('GET', "/api/v1/people/{$good->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);
        $outside = $this->callOperation('GET', "/api/v1/people/{$none->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);

        $this->assertSame([null, $alsoGood->public_id, true], [$placed->json('previous'), $placed->json('next.id'), $placed->json('inList')], 'The one between, of no standing, is passed over.');
        $this->assertSame([null, null, false], [$placed->json('place'), $placed->json('total'), $placed->json('totalIsMore')]);
        $this->assertSame([$good->public_id, $alsoGood->public_id, false], [$outside->json('previous.id'), $outside->json('next.id'), $outside->json('inList')]);
    }

    public function test_a_filter_or_an_order_the_list_refuses_is_refused_and_so_is_a_field_it_does_not_take(): void
    {
        $person = $this->person();
        [$narrow, $listOnly] = $this->keysHolding([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], [Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $as = $this->signedIn($this->staff([Permission::MembersPersonListView, Permission::MembersPersonView]));
        $path = "/api/v1/people/{$person->public_id}/neighbors";
        $countedBefore = (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');

        $this->callOperation('GET', $path.'?standing=good', headers: $narrow)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.devMessage', fn (string $message): bool => str_contains($message, 'members.membership.view'));
        $this->callOperation('GET', $path.'?hasSignIn=true&sort=-createdAt', headers: $narrow)->assertStatus(200);
        $this->callOperation('GET', $path, headers: $listOnly)->assertStatus(404);
        $this->assertSame($countedBefore + 2, (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count'), 'Each refusal is counted as a security event.');
        $this->callOperation('GET', $path.'?sort=standing', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        $this->callOperation('GET', $path.'?cursor=abc', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?undeclared=1', headers: $as)->assertStatus(400);
    }

    public function test_a_person_the_caller_may_not_name_is_answered_as_an_id_that_names_nobody(): void
    {
        $as = $this->signedIn($this->staff([Permission::MembersPersonListView, Permission::MembersPersonView]));
        $hidden = $this->person();
        $hiding = new HidingPermissionAnswer($this->app->make(PermissionFunction::class));
        $this->app->instance(PermissionAnswer::class, $hiding);
        $hiding->hide($hidden->publicId(), VisibilityClass::Name);

        $badInput = $this->callOperation('GET', "/api/v1/people/{$hidden->public_id}/neighbors?undeclared=1", headers: $as);
        $read = $this->callOperation('GET', "/api/v1/people/{$hidden->public_id}/neighbors", headers: $as);
        $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'/neighbors?undeclared=1', headers: $as);

        $this->assertSame($unknown->assertStatus(404)->getContent(), $badInput->getContent());
        $this->assertSame($unknown->getContent(), $read->getContent());
    }

    public function test_a_caller_without_the_list_is_refused_for_a_person_on_record_as_for_one_who_is_not(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $as = $this->signedIn($guardian);

        $child = $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/neighbors", headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'/neighbors', headers: $as);

        $this->assertSame(403, $child->getStatusCode(), 'A relationship gives no list.');
        $this->assertSame($missing->json(), $child->json());
    }

    /**
     * The ids of a list of people, every page of two followed.
     *
     * @param  string  $list  The list's address, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function listedIds(string $list, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * The headers of integration keys calling alone, each given exactly some permissions.
     *
     * @param  list<Permission>  ...$held  What each key holds.
     * @return list<array<string, string>>
     */
    private function keysHolding(array ...$held): array
    {
        $given = [];
        $headers = [];
        foreach ($held as $permissions) {
            $keyId = $this->ids->next();
            $given[$keyId->value] = $permissions;
            $token = $this->ids->next()->value;
            $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
            $headers[] = ['Authorization' => 'Bearer '.$token];
        }
        $this->app->instance(KeyPermissions::class, new FixedKeyPermissions($given));
        $this->app->instance(IntegrationKeyVerifier::class, new RecordingKeyVerifier);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(PermissionAnswer::class);

        return $headers;
    }
}
