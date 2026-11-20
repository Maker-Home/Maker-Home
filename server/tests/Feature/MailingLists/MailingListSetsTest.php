<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\MailingLists\MailingList;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What the screens of mailing lists need of the sets of people (docs/design.md MSG-3, API-25): each set's
 * type of record, a list's set with the record it names by its name, and each member with their person,
 * a page of lists and a page of members each read in a fixed number of statements.
 */
final class MailingListSetsTest extends MailingListsTestCase
{
    /**
     * The statements the API layer makes for each person an answer names, as it asks the permission function
     * what the caller sees of that person.
     */
    private const array WRITER_ASKS = [
        'select * from "people" where "public_id" = ? and "merged_into_person_id" is null limit 1',
        'select "household_id" from "household_members" where "person_id" in (?, ?) and "last_day" is null',
    ];

    public function test_each_set_says_the_type_of_record_it_is_chosen_with(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesListView]);

        $sets = (array) $this->callOperation('GET', '/api/v1/peopleSets?limit=200', headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([
            'goodStanding' => null, 'goodStandingOrGrace' => null, 'onPlan' => 'plan', 'roleHolders' => 'role',
            'certificationHolders' => 'certification', 'eventRegistrants' => 'event', 'instructors' => null, 'completedCourse' => 'course',
        ], ApiTestCase::withoutTags(array_column($sets, 'recordType', 'set')));
        $this->assertSame(['the holders of one certification', 'the people registered for one event', 'instructors', 'the people who completed one course'], array_slice(array_column($sets, 'words'), 4));
    }

    public function test_a_list_names_the_record_of_its_set_and_null_for_one_no_longer_on_record(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesListView]);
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

    public function test_a_page_of_lists_names_every_record_in_one_statement_for_each_set(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesListView]);
        $this->lists->computed(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role([])->public_id));
        $few = $this->rolesNamedOnAPage($as);
        foreach (range(1, 4) as $more) {
            $this->lists->computed(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role([])->public_id));
        }

        $this->assertSame([1, 1], [$few, $this->rolesNamedOnAPage($as)], 'The roles are named in one statement, however many lists name one.');
    }

    public function test_a_page_of_members_names_every_person_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesListViewMembers, Permission::MembersPersonView]);
        $holders = [$this->holder(), $this->holder()];
        $role = $this->role($holders);
        $list = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $few = $this->statementsOfMembers($list, $as, 2);
        foreach (range(1, 4) as $more) {
            $holder = $this->holder();
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system()));
        }

        $this->assertSame($few, $this->statementsOfMembers($list, $as, 6), 'Six members cost what two do.');
    }

    /**
     * A role with no permissions, held by some people.
     *
     * @param  list<Person>  $holders  Who holds it.
     */
    private function role(array $holders): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Sample role '.$this->ids->next()->value, new AreaLevels($levels), []));
        foreach ($holders as $holder) {
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system()));
        }

        return $role;
    }

    /**
     * A person whose address messages go to is known to be theirs.
     */
    private function holder(): Person
    {
        $person = $this->people->withSignIn();
        $this->knownAddress($person);

        return $person;
    }

    /**
     * How many statements a read of the first page of lists makes that name roles, after the same read once
     * before.
     *
     * @param  array<string, string>  $as  Who calls.
     */
    private function rolesNamedOnAPage(array $as): int
    {
        $path = '/api/v1/mailingLists?limit=200';
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return count(array_filter($log, static fn (array $query): bool => str_contains((string) $query['query'], 'from "roles" where "public_id" in')));
    }

    /**
     * How many statements a read of a list's members makes, after the same read once before, holding how many
     * members it names: those of the API layer's own check of each person written left aside, which every
     * answer that names people makes.
     *
     * @param  MailingList  $list  The list.
     * @param  array<string, string>  $as  Who calls.
     * @param  int  $named  How many members the page must name.
     */
    private function statementsOfMembers(MailingList $list, array $as, int $named): int
    {
        $path = '/api/v1/mailingLists/'.$list->public_id.'/members?limit=200';
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $items = (array) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('items');
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount($named, array_filter(array_column($items, 'person')));

        return count(array_filter($log, static fn (array $query): bool => ! in_array((string) $query['query'], self::WRITER_ASKS, true)));
    }
}
