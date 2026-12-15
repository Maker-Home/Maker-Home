<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationState;
use App\Models\Certifications\CertificationHolding;

/**
 * Who reaches a holding of a certification (docs/design.md PRM-5, D142, SEC-10, CERT-10): an area's
 * steward grants, revokes and lists the holdings of the certifications managed from their area and every
 * area inside it, and is answered for any other as for one that does not exist; an instructor for one
 * program does the same for what the program grants or refreshes; a person reads their own, with a personal
 * token too, and an adult of a household those of its people, and anyone else's id is answered as an id
 * that names nobody. The list of holdings keeps to a certification and to a state, worked out as the
 * holding's own read works it out.
 */
final class CertificationHoldingAuthorizationTest extends CertificationsTestCase
{
    public function test_a_steward_grants_revokes_and_lists_their_own_areas_certifications_alone(): void
    {
        $admin = $this->keeper();
        [$shop, $room] = $this->chain($admin['headers'], 2);
        $ours = $this->certification($admin['headers'], ['areaId' => $room]);
        $theirs = $this->certification($admin['headers'], ['areaId' => $this->area($admin['headers'])]);
        $person = $this->people->person();
        $steward = $this->limited(HoldingLimitType::Area, $shop);
        $outside = (string) $this->grant($admin['headers'], $person, $theirs)->assertStatus(200)->json('id');

        $inside = (string) $this->grant($steward['headers'], $person, $ours)->assertStatus(200)->assertJsonPath('lastGrant.grantedBy.id', $steward['person']->public_id)->json('id');
        $this->grant($steward['headers'], $person, $theirs)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['certificationId']]]);
        $this->assertSame([$inside], $this->ids($this->callOperation('GET', $this->holdingsOf($person), headers: $steward['headers'])));
        $this->assertSame([$inside], $this->ids($this->callOperation('GET', '/api/v1/certificationHoldings?limit=200', headers: $steward['headers'])));
        foreach (['GET' => '', 'POST' => '/revoke'] as $method => $tail) {
            $this->callOperationFromRead($method, '/api/v1/certificationHoldings/'.$outside.$tail, $method === 'POST' ? ['reason' => 'Not theirs.'] : null, $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$outside.'/grants', headers: $steward['headers'])->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$inside.'/revoke', ['reason' => 'Left the shop rules.'], $steward['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked');

        $this->assertNull($this->stored(CertificationHolding::class)->where('public_id', $outside)->value('revoked_at'));
    }

    public function test_a_steward_who_may_not_see_a_persons_name_is_answered_as_for_nobody_and_grants_nothing(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $id = $this->certification($admin['headers'], ['areaId' => $shop]);
        $person = $this->people->person();
        $steward = $this->limited(HoldingLimitType::Area, $shop, seesPeople: false);

        $this->grant($steward['headers'], $person, $id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->grant($steward['headers'], $this->ids->next()->value, $id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->holdingsOf($person), headers: $steward['headers'])->assertStatus(403);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_the_list_gives_every_holding_under_the_limit_naming_its_holder_whether_or_not_the_caller_reads_people(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $id = $this->certification($admin['headers'], ['areaId' => $shop]);
        $this->grant($admin['headers'], $this->people->person(name: 'Avery Example'), $id)->assertStatus(200);
        $this->grant($admin['headers'], $this->people->person(name: 'Blake Example'), $id)->assertStatus(200);
        $naming = $this->limited(HoldingLimitType::Area, $shop);
        $blind = $this->limited(HoldingLimitType::Area, $shop, seesPeople: false);
        $list = '/api/v1/certificationHoldings?limit=1&certificationId='.$id;

        foreach ([$naming, $blind] as $who) {
            $this->callOperation('GET', $list, headers: $who['headers'])->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.person.name', 'Avery Example');
        }
    }

    public function test_an_instructor_grants_what_their_program_grants_or_refreshes_and_nothing_else(): void
    {
        $admin = $this->keeper();
        $program = $this->program();
        $granted = $this->certification($admin['headers'], ['programId' => $program]);
        $refreshed = $this->certification($admin['headers'], ['refresherProgramId' => $program]);
        $other = $this->certification($admin['headers'], ['programId' => $this->program()]);
        $instructor = $this->limited(HoldingLimitType::Program, $program, [Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView]);
        $person = $this->people->person();

        $this->grant($instructor['headers'], $person, $granted)->assertStatus(200);
        $this->grant($instructor['headers'], $person, $refreshed)->assertStatus(200);
        $this->grant($instructor['headers'], $person, $other)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $revoke = (string) $this->grant($admin['headers'], $person, $other)->assertStatus(200)->json('id');

        // The person is no student of a program they are listed on, so a holding of theirs is not the role's to read,
        // in the list of their holdings as by its id (PRM-5; RowsAuthorizationTest holds a student's).
        $this->callOperation('GET', $this->holdingsOf($person), headers: $instructor['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$revoke.'/revoke', ['reason' => 'Not theirs.'], $instructor['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.revoke');
    }

    public function test_a_person_reads_their_own_and_an_adult_of_the_household_reads_its_people_and_nobody_else_does(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers']);
        ['adult' => $adult, 'minor' => $minor] = $this->people->household();
        $holder = $this->callers->signedIn($minor);
        $relative = $this->callers->signedIn($adult);
        $stranger = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($minor);
        $holdingId = (string) $this->grant($admin['headers'], $minor, $id)->assertStatus(200)->json('id');

        foreach ([$holder, $relative, $personal] as $who) {
            $this->assertSame([$holdingId], $this->ids($this->callOperation('GET', $this->holdingsOf($minor), headers: $who['headers'])));
            $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: $who['headers'])->assertStatus(200)->assertJsonPath('person.id', $minor->public_id);
            $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId.'/grants', headers: $who['headers'])->assertStatus(200);
        }
        $this->callOperation('GET', $this->holdingsOf($minor), headers: $stranger['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->holdingsOf($this->ids->next()->value), headers: $stranger['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: $stranger['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$this->ids->next()->value, headers: $stranger['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/certificationHoldings', headers: $holder['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->grant($holder['headers'], $minor, $id)->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$holdingId.'/revoke', ['reason' => 'Mine.'], $holder['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.revoke');
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$holdingId.'/revoke', ['reason' => 'Mine.'], $personal['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.revoke');
    }

    public function test_the_list_keeps_to_a_certification_and_to_each_state_as_the_holdings_own_read_says(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']]);
        $forever = $this->certification($admin['headers']);
        $people = [];
        $elapsed = 0;
        // Each grant is made the given days before the last day here, so each holding stands one way then.
        foreach (['lapsed' => 45, 'expired' => 35, 'due' => 22, 'early' => 21, 'current' => 5, 'revoked' => 3] as $name => $daysBefore) {
            $this->travel(45 - $daysBefore - $elapsed)->days();
            $elapsed = 45 - $daysBefore;
            $admin = $this->keeper();
            $people[$name] = $this->people->person();
            $this->grant($admin['headers'], $people[$name], $id)->assertStatus(200);
        }
        $this->travel(45 - $elapsed)->days();
        $admin = $this->keeper();
        $this->grant($admin['headers'], $people['early'], $id)->assertStatus(200)->assertJsonPath('state', 'current');
        $revoked = $this->ids($this->callOperation('GET', $this->holdingsOf($people['revoked']), headers: $admin['headers']))[0];
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$revoked.'/revoke', ['reason' => 'Revoked for the list.'], $admin['headers'])->assertStatus(200);
        $this->grant($admin['headers'], $people['current'], $forever)->assertStatus(200);
        $expected = ['lapsed' => 'lapsed', 'expired' => 'expired', 'due' => 'dueForRenewal', 'early' => 'current', 'current' => 'current', 'revoked' => 'revoked'];

        $listed = [];
        foreach (CertificationState::cases() as $state) {
            $page = $this->callOperation('GET', '/api/v1/certificationHoldings?limit=200&certificationId='.$id.'&state='.$state->value, headers: $admin['headers']);
            foreach ((array) $page->assertStatus(200)->json('items') as $item) {
                $this->assertIsArray($item);
                $this->assertSame($state->value, $item['state'], 'The filter keeps what the read says.');
                $listed[$item['person']['id']] = $item['state'];
            }
        }

        foreach ($expected as $name => $state) {
            $this->assertSame($state, $listed[$people[$name]->public_id] ?? null, $name);
        }
        $this->assertCount(6, $listed, 'The filter by certification leaves the one that never expires out.');
        $all = $this->callOperation('GET', '/api/v1/certificationHoldings?limit=200&certificationId='.$id, headers: $admin['headers']);
        $this->assertCount(6, $this->ids($all));
        $this->assertSame([], $this->ids($this->callOperation('GET', '/api/v1/certificationHoldings?certificationId='.$this->ids->next()->value, headers: $admin['headers'])));
    }
}
