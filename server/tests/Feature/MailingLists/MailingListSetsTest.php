<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What the screens of mailing lists need of the sets of people: each set's type of record, a list's set with the record
 * it names, and each member with their person, read in a fixed number of statements (MSG-3, API-25).
 */
final class MailingListSetsTest extends MailingListsTestCase
{
    public function test_each_set_says_the_type_of_record_it_is_chosen_with(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesPeopleSetView]);

        $sets = (array) $this->callOperation('GET', '/api/v1/peopleSets?limit=200', headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([
            'goodStanding' => null, 'goodStandingOrGrace' => null, 'onPlan' => 'plan', 'roleHolders' => 'role',
            'certificationHolders' => 'certification', 'sessionRegistrants' => 'event', 'instructors' => null, 'completedProgram' => 'program',
        ], ApiTestCase::withoutTags(array_column($sets, 'recordType', 'set')));
        $this->assertSame(['the holders of one certification', 'the people registered for one event', 'instructors', 'the people who completed one program'], array_slice(array_column($sets, 'words'), 4));
    }

    public function test_a_list_names_the_record_of_its_set_and_null_for_one_no_longer_on_record(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListView]);
        $role = $this->role([]);
        $named = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $gone = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role([])->public_id));
        DB::transaction(function () use ($gone): void {
            $gone->people_set_record = $this->unknownId()->value;
            $gone->save();
        });
        $none = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::Instructors));

        $this->callOperation('GET', '/api/v1/mailingLists/'.$named->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('peopleSet', ['set' => 'roleHolders', 'record' => ['id' => $role->public_id, 'name' => $role->name]]);
        $this->callOperation('GET', '/api/v1/mailingLists/'.$gone->public_id, headers: $as)->assertStatus(200)->assertJsonPath('peopleSet', ['set' => 'roleHolders', 'record' => null]);
        $this->callOperation('GET', '/api/v1/mailingLists/'.$none->public_id, headers: $as)->assertStatus(200)->assertJsonPath('peopleSet', ['set' => 'instructors', 'record' => null]);
    }

    /**
     * A role with no permissions, held by some people.
     *
     * @param  list<Person>  $holders  Who holds it.
     */
    private function role(array $holders): Role
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Sample role '.$this->ids->next()->value, []));
        foreach ($holders as $holder) {
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system()));
        }

        return $role;
    }
}
