<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Models\People\Affiliation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/**
 * The operations of a person's affiliations for a lower price: an admin records one by its type and the day it expires,
 * nobody records their own, an admin ends one with a reason, and a person lists their own without who recorded each
 * (MEM-23, SEC-10, PRM-10, AUD-1).
 */
final class AffiliationOperationsTest extends AffiliationsTestCase
{
    use CountsStatements;

    public function test_an_admin_records_an_affiliation_as_the_one_who_recorded_it_now_and_the_trail_says_who(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $type = $this->affiliationType();

        $response = $this->callOperation('POST', $this->affiliationsOf($person), ['affiliationTypeId' => $type->public_id, 'expiresOn' => $this->dayIn(90)], $this->signedIn($admin));

        $response->assertStatus(201)->assertJsonPath('personId', $person->public_id)->assertJsonPath('affiliationType.id', $type->public_id)
            ->assertJsonPath('affiliationType.name', $type->name)->assertJsonPath('expiresOn', $this->dayIn(90))->assertJsonPath('holds', true)
            ->assertJsonPath('recordedBy.id', $admin->public_id)->assertJsonPath('endedAt', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $stored = $this->stored(Affiliation::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([$person->id, $type->id, $admin->id], [$stored->person_id, $stored->affiliation_type_id, $stored->recorded_by_person_id]);
        $entry = DB::table('audit_entries')->where('record_type', 'affiliation')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$admin->public_id, 'recordAffiliation', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
    }

    public function test_nobody_records_their_own_affiliation_whatever_they_hold_and_a_key_never_its_makers(): void
    {
        $type = $this->affiliationType();
        $admin = $this->admin();
        $body = ['affiliationTypeId' => $type->public_id, 'expiresOn' => $this->dayIn(30)];

        $this->callOperation('POST', $this->affiliationsOf($admin), $body, $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', 'You can\'t record your own affiliation. Another person records it.');
        $this->callOperation('POST', $this->affiliationsOf($admin), $body, $this->key([Permission::MembersPersonView, Permission::MembersAffiliationCreate], $admin))
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(Affiliation::class)->where('person_id', $admin->id)->count());
    }

    public function test_a_key_given_the_permission_records_an_affiliation_that_names_the_key(): void
    {
        $person = $this->person();
        $type = $this->affiliationType();

        $this->callOperation('POST', $this->affiliationsOf($person), ['affiliationTypeId' => $type->public_id, 'expiresOn' => $this->dayIn(30)], $this->key([Permission::MembersPersonView, Permission::MembersAffiliationCreate]))
            ->assertStatus(201);

        $stored = $this->stored(Affiliation::class)->where('person_id', $person->id)->sole();
        $this->assertSame(null, $stored->recorded_by_person_id);
        $this->assertNotNull($stored->recorded_by_integration_key_id);
    }

    public function test_a_page_of_four_affiliations_costs_the_statements_of_one(): void
    {
        $person = $this->person();
        $as = $this->signedIn($this->staff(self::RECORDER));
        $page = fn (): mixed => $this->callOperation('GET', $this->affiliationsOf($person), headers: $as)->assertStatus(200);
        $recorded = fn (): Affiliation => $this->affiliationOf($person, $this->affiliationType(), $this->staff(self::RECORDER));
        $recorded();
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $recorded();
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four affiliations, each of a type and a recorder of its own, cost what one does.');
    }

    public function test_a_retired_type_and_a_day_before_today_are_refused(): void
    {
        $person = $this->person();
        $admin = $this->signedIn($this->staff(self::RECORDER));
        $retired = $this->affiliationType();
        $this->callOperationFromRead('DELETE', '/api/v1/affiliationTypes/'.$retired->public_id, null, $this->signedIn($this->staff(self::NAMER)))->assertStatus(200);

        $this->callOperation('POST', $this->affiliationsOf($person), ['affiliationTypeId' => $retired->public_id, 'expiresOn' => $this->dayIn(30)], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->affiliationsOf($person), ['affiliationTypeId' => $this->affiliationType()->public_id, 'expiresOn' => $this->dayIn(-1)], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['expiresOn']]]);

        $this->assertSame(0, $this->stored(Affiliation::class)->where('person_id', $person->id)->count());
    }

    public function test_an_admin_ends_an_affiliation_with_a_reason_once(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $affiliation = $this->affiliationOf($person, $this->affiliationType(), $admin);
        $path = $this->affiliationsOf($person).'/'.$affiliation->public_id.'/end';

        $this->callOperationFromRead('POST', $path, ['reason' => 'No longer enrolled'], $this->signedIn($admin))
            ->assertStatus(200)->assertJsonPath('holds', false)->assertJsonPath('endReason', 'No longer enrolled')->assertJsonPath('endedBy.id', $admin->public_id);
        $this->callOperationFromRead('POST', $path, ['reason' => 'Again'], $this->signedIn($admin))->assertStatus(409)->assertJsonPath('error.code', 'alreadyEnded');

        $stored = $this->stored(Affiliation::class)->whereKey($affiliation->id)->sole();
        $this->assertSame(['No longer enrolled', $admin->id], [$stored->end_reason, $stored->ended_by_person_id]);
    }

    public function test_a_person_lists_their_own_without_who_recorded_or_ended_each_or_why(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $type = $this->affiliationType();
        $older = $this->affiliationOf($person, $type, $admin);
        $newer = $this->affiliationOf($person, $type, $admin, 5);

        $own = $this->callOperation('GET', $this->affiliationsOf($person), headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame([$newer->public_id, $older->public_id], array_column((array) $own->json('items'), 'id'));
        $this->assertSame(['id', 'etag', 'personId', 'affiliationType', 'expiresOn', 'holds', 'recordedAt', 'endedAt'], array_keys((array) $own->json('items.0')));
        $this->assertSame('no-store', $own->headers->get('Cache-Control'));
        $this->callOperation('GET', $this->affiliationsOf($person), headers: $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersAffiliationView])))
            ->assertStatus(200)->assertJsonPath('items.0.recordedBy.id', $admin->public_id)->assertJsonPath('items.0.endReason', null);
    }

    public function test_the_include_is_given_with_the_permission_left_out_without_it_and_continued_by_the_list(): void
    {
        $person = $this->person();
        $type = $this->affiliationType();
        $admin = $this->admin();
        $affiliation = $this->affiliationOf($person, $type, $admin);

        $own = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=affiliations', headers: $this->signedIn($person))->assertStatus(200);
        $other = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=affiliations', headers: $this->signedIn($this->staff([Permission::MembersPersonView])))->assertStatus(200);

        $own->assertJsonPath('included.affiliations.items.0.id', $affiliation->public_id)->assertJsonPath('included.affiliations.totalSize', 1);
        $this->assertSame(false, array_key_exists('recordedBy', (array) $own->json('included.affiliations.items.0')));
        $this->assertNotContains('affiliations', (array) $other->json('includable'));
        $this->assertSame(null, $other->json('included.affiliations'));
    }
}
