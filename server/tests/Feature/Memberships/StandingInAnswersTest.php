<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Memberships\AssignmentKind;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Support\Refusal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * A person's own standing and a household's plan in the people part's answers (docs/design.md MEM-6,
 * MEM-2, PRM-15, D187, ADM-2): readPerson and listPeople carry where the person stands now, derived as
 * it is read, to whoever may see the person's memberships; readHousehold carries the plan the account is
 * on, which a person under 18 on it reads too. Nothing read is stored. A key sees standing only as its
 * permissions show the account, and cannot learn it from a list's filters either (SEC-10, PRM-12).
 */
final class StandingInAnswersTest extends MembershipsTestCase
{
    public function test_each_person_covered_by_a_family_membership_reads_their_own_standing_a_person_under_18_included(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->family();
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(scope: TokenScope::PersonalToken, person: $minor);
        $entries = $this->auditEntries();

        foreach ([[$payer, $asPayer], [$adult, $asAdult], [$minor, $asMinor]] as [$person, $as]) {
            $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('standing', 'good');
        }
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asPayer)->assertStatus(200)->assertJsonPath('standing', 'good');
        $this->assertSame($entries, $this->auditEntries(), 'Reading stored nothing.');

        $this->travel(60)->days();
        [, $asAdultLater] = $this->signedIn(person: $adult);
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asAdultLater)->assertStatus(200)->assertJsonPath('standing', 'lapsed');
    }

    public function test_the_standing_is_seen_only_by_whoever_may_see_the_person_s_memberships(): void
    {
        ['payer' => $payer, 'minor' => $minor] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor();
        $this->fixture->inGoodStanding(holder: $child);
        $nobody = $this->people->person();
        [, $asNobody] = $this->signedIn(person: $nobody);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $accounts] = $this->signedIn([Permission::MembersPersonView, Permission::MembersMembershipView]);

        $this->callOperation('GET', '/api/v1/people/'.$nobody->public_id, headers: $asNobody)->assertStatus(200)->assertJsonPath('standing', null);
        $byGuardian = (array) $this->callOperation('GET', '/api/v1/people/'.$child->public_id, headers: $asGuardian)->assertStatus(200)->json();
        $this->assertArrayHasKey('email', $byGuardian, 'A guardian sees the child\'s profile.');
        $this->assertArrayNotHasKey('standing', $byGuardian, 'A guardian does not see the child\'s account (PRM-15).');
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $accounts)->assertStatus(200)->assertJsonPath('standing', 'good');
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value, headers: $asMinor)->assertStatus(404);
        $this->assertSame($missing->getContent(), $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $asMinor)->assertStatus(404)->getContent(), 'A person under 18 reads nothing of the payer\'s record.');
    }

    public function test_the_people_list_carries_each_person_s_standing(): void
    {
        ['adult' => $adult] = $this->fixture->family();
        [, $as] = $this->signedIn([Permission::MembersPersonList, Permission::MembersPersonView, Permission::MembersMembershipView]);

        $page = $this->callOperation('GET', '/api/v1/people?search='.urlencode($adult->name), headers: $as)->assertStatus(200);

        $this->assertSame([$adult->public_id => 'good'], array_column((array) $page->json('items'), 'standing', 'id'), 'A person their household\'s membership covers stands in good standing on the list.');
    }

    public function test_the_people_list_derives_everyone_s_standing_as_each_is_read_alone_in_reads_that_do_not_grow_with_the_page(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersPersonList, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $tag = 'Batch'.bin2hex(random_bytes(4));
        $good = $this->people->person(name: "{$tag} Good");
        $this->fixture->inGoodStanding(holder: $good);
        $none = $this->people->person(name: "{$tag} None");
        $suspended = $this->people->person(name: "{$tag} Suspended");
        $this->fixture->inGoodStanding(holder: $suspended);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($suspended, 'For the test.', $admin));
        $wider = 'Wide'.bin2hex(random_bytes(4));
        for ($n = 0; $n < 6; $n++) {
            $this->fixture->inGoodStanding(holder: $this->people->person(name: "{$wider} Member {$n}"));
        }

        $few = $this->membershipReads(fn (): mixed => $this->callOperation('GET', '/api/v1/people?search='.$tag, headers: $as)->assertStatus(200)->json('items'));
        $many = $this->membershipReads(fn (): mixed => $this->callOperation('GET', '/api/v1/people?search='.$wider, headers: $as)->assertStatus(200)->json('items'));
        $kept = $this->callOperation('GET', '/api/v1/people?search='.$tag.'&standing=suspended', headers: $as)->assertStatus(200);

        $this->assertSame([$good->public_id => 'good', $none->public_id => null, $suspended->public_id => 'suspended'], array_column((array) $few['answer'], 'standing', 'id'));
        foreach ([$good, $none, $suspended] as $person) {
            $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->json('standing'), array_column((array) $few['answer'], 'standing', 'id')[$person->public_id]);
        }
        $this->assertCount(6, (array) $many['answer']);
        $this->assertSame($few['reads'], $many['reads'], 'Twice the people, the same reads of the memberships.');
        $this->assertSame([$suspended->public_id], array_column((array) $kept->json('items'), 'id'));
    }

    public function test_a_household_names_the_plan_its_account_is_on_for_everyone_on_it_and_none_where_nothing_covers_it(): void
    {
        ['membership' => $membership, 'household' => $household, 'payer' => $payer, 'minor' => $minor] = $this->fixture->family();
        $plan = $this->stored(Plan::class)->whereKey($membership->plan_id)->firstOrFail();
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asStranger] = $this->signedIn();
        $path = '/api/v1/households/'.$household->public_id;

        foreach (['the payer' => $asPayer, 'a person under 18 on it' => $asMinor] as $who => $as) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame(['id', 'payer', 'people', 'plan'], array_keys((array) $read->json()), $who);
            $this->assertSame(['id' => $plan->public_id, 'name' => $plan->name], $read->json('plan'), $who);
        }
        $missing = $this->callOperation('GET', '/api/v1/households/'.$this->unknownId()->value, headers: $asStranger)->assertStatus(404);
        $this->assertSame($missing->getContent(), $this->callOperation('GET', $path, headers: $asStranger)->assertStatus(404)->getContent());

        [$admin] = $this->signedIn();
        $assigned = $this->app->make(Memberships::class)->assign($payer, $this->fixture->plan(4), AssignmentKind::Sponsored, 'Sponsored.', $this->fixture->day(40), $admin);
        $this->assertInstanceOf(Membership::class, $assigned);
        $this->travel(30)->days();
        [, $later] = $this->signedIn(person: $payer);
        $newer = $this->stored(Plan::class)->whereKey($assigned->plan_id)->firstOrFail();
        $this->callOperation('GET', $path, headers: $later)->assertStatus(200)->assertJsonPath('plan.id', $newer->public_id);

        $this->travel(30)->days();
        [, $last] = $this->signedIn(person: $payer);
        $this->callOperation('GET', $path, headers: $last)->assertStatus(200)->assertJsonPath('plan.id', $plan->public_id);

        ['household' => $uncovered, 'payer' => $alone] = $this->people->household();
        [, $asAlone] = $this->signedIn(person: $alone);
        $this->callOperation('GET', '/api/v1/households/'.$uncovered->public_id, headers: $asAlone)->assertStatus(200)->assertJsonPath('plan', null);
    }

    public function test_a_key_that_may_read_a_person_and_not_their_memberships_sees_no_standing_and_no_household(): void
    {
        ['adult' => $adult] = $this->fixture->family();
        $key = $this->key([Permission::MembersPersonView]);

        $read = (array) $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $key)->assertStatus(200)->json();

        $this->assertSame($adult->public_id, $read['id'] ?? null);
        $this->assertArrayNotHasKey('standing', $read);
        $this->assertArrayNotHasKey('householdId', $read);
    }

    public function test_a_key_that_may_only_list_memberships_is_refused_the_list_and_cannot_learn_standing_from_the_filters(): void
    {
        ['membership' => $membership, 'household' => $household] = $this->fixture->family();
        $plan = $this->stored(Plan::class)->whereKey($membership->plan_id)->firstOrFail();
        $key = $this->key([Permission::MembersMembershipList]);
        $countedBefore = (int) DB::table('security_events')->where('kind', 'permissionRefused')->sum('count');

        foreach (['', 'standing=good', 'planId='.$plan->public_id, 'householdId='.$household->public_id, 'sort=paidThrough'] as $asked) {
            $this->callOperation('GET', '/api/v1/memberships?'.$asked, headers: $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
                ->assertJsonPath('error.devMessage', fn (string $message): bool => str_contains($message, 'members.membership.view'));
        }
        $this->assertSame($countedBefore + 5, (int) DB::table('security_events')->where('kind', 'permissionRefused')->sum('count'), 'Each refusal, with no filter as with one, is counted as a security event.');
        [, $accounts] = $this->signedIn([Permission::MembersMembershipList, Permission::MembersMembershipView]);
        $this->callOperation('GET', '/api/v1/memberships?householdId='.$household->public_id, headers: $accounts)->assertStatus(200)->assertJsonPath('items.0.id', $membership->public_id);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'endsAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * What a call answers, and how many statements it ran that read the memberships table.
     *
     * @param  \Closure(): mixed  $call  The call.
     * @return array{answer: mixed, reads: int}
     */
    private function membershipReads(\Closure $call): array
    {
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, 'from "memberships"')) {
                $reads++;
            }
        });
        $answer = $call();

        return ['answer' => $answer, 'reads' => $reads];
    }
}
