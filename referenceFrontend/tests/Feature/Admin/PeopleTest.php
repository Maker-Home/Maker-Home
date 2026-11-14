<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;

/**
 * The list of people, a new person and a person's page (docs/design.md ADM-1, ADM-2, MEM-1, MEM-13,
 * MEM-14, MIG-25): what each sends the API and shows of its answers, and every refusal in the API's words.
 */
final class PeopleTest extends AdminTestCase
{
    private const string PEOPLE = '/api/v1/people';

    public function test_the_list_sends_its_search_filters_and_sort_and_pages_with_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPlanView, PermissionKey::MembersPersonCreate);
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER, ['name' => 'Ada Sample', 'suspended' => true])], 'peopleNext'));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $response = $this->get('/admin/people?search=ada&standing=grace&planId=PlanPlanPlanPlanPlan01&suspended=yes&hasSignIn=no&sort=-name&standingTypo=1')->assertOk();

        $this->assertSame(['search' => 'ada', 'standing' => 'grace', 'planId' => 'PlanPlanPlanPlanPlan01', 'suspended' => 'true', 'hasSignIn' => 'false', 'sort' => '-name'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $response->assertSee('Ada Sample')->assertSee('Suspended')->assertSee('Sample plan')->assertSee('New person');
        $response->assertSee('cursor=peopleNext', false)->assertSee('search=ada', false);
        self::assertNothingInline($response);
    }

    public function test_a_search_the_api_refuses_is_shown_above_the_list_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->answer('GET', self::PEOPLE, 400, self::refusal('malformed', 'A search is at least two letters.', ['search' => 'Type at least two letters.']));

        $this->get('/admin/people?search=a')->assertOk()->assertSee('A search is at least two letters.')->assertSee('data-testid="peopleFilters"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_list_is_not_offered_to_a_person_who_may_not_list_people_and_the_api_refuses_it(): void
    {
        $this->holding(PermissionKey::SystemQueueWork);
        $this->api->answer('GET', self::PEOPLE, 403, self::refusal('permissionMissing', 'You may not list people.'));

        $response = $this->get('/admin/people')->assertOk();

        $response->assertDontSee('<span class="nav-link-title">People</span>', false);
        $response->assertSee('You may not list people.')->assertDontSee('New person');
    }

    public function test_a_new_person_is_sent_as_typed_and_their_page_warns_of_the_people_they_look_like(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonMerge);
        $this->api->answer('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER), 'possibleDuplicates' => [['id' => self::THIRD, 'name' => 'Looks Alike']]]);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER));

        $this->post('/admin/people', [
            'name' => 'New Person',
            'email' => 'new@example.org',
            'phone' => '',
            'dateOfBirth' => self::on('-20 years'),
            'postalAddress' => ['lines' => ['1 Sample Street', '', ''], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => '', 'phone' => '', 'relationship' => ''],
        ])->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER);

        $this->assertSame([
            'name' => 'New Person',
            'email' => 'new@example.org',
            'phone' => null,
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => null,
            'dateOfBirth' => self::on('-20 years'),
        ], $this->api->callsTo('POST', self::PEOPLE)[0]['body']);
        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $page->assertSee('data-testid="looksLike"', false)->assertSee('Looks Alike');
        $page->assertSee('href="http://localhost/admin/people/'.self::THIRD.'/merges/'.self::OTHER.'"', false);
    }

    public function test_a_refused_new_person_comes_back_with_the_field_marked_and_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate);
        $this->api->answer('POST', self::PEOPLE, 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']));

        $this->post('/admin/people', ['name' => 'Kept Name', 'email' => 'not an address'])->assertRedirect('http://localhost/admin/people/new');
        $page = $this->get('/admin/people/new')->assertOk();

        $page->assertSee('This is not an email address.')->assertSee('value="Kept Name"', false)->assertSee('value="not an address"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="create-email"/', (string) $page->getContent());
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_persons_page_shows_only_the_fields_the_api_answers(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, ['id' => self::OTHER, 'name' => 'Name Only']);

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('Name Only');
        foreach (['Email for messages', 'Date of birth', 'Signs in with', 'Suspended', 'On record since', 'data-testid="guardians"', 'data-testid="detailsForm"'] as $absent) {
            $page->assertDontSee($absent, false);
        }
        $this->assertSame([self::PEOPLE.'/'.self::OTHER, '/api/v1/tokens/current', self::PEOPLE.'/'.self::ME.'/permissions'], array_column($this->api->calls, 'path'), 'Nothing beside the record is asked of a person who may not see it.');
    }

    public function test_a_persons_page_shows_each_part_the_person_may_see(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonList, PermissionKey::MembersMembershipView, PermissionKey::SystemRoleView, PermissionKey::MessagesRecordView, PermissionKey::MembersMembershipAssign);
        $person = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('GET', $person, 200, self::person(self::OTHER, [
            'householdId' => 'HouseHouseHouseHouse01',
            'suspended' => true,
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedByPersonId' => self::ME],
        ]));
        $this->api->answer('GET', $person.'/possibleDuplicates', 200, self::page([['id' => self::THIRD, 'name' => 'Near Twin']]));
        $this->api->answer('GET', '/api/v1/households/HouseHouseHouseHouse01', 200, ['id' => 'HouseHouseHouseHouse01', 'payer' => ['id' => self::THIRD, 'name' => 'The Payer'], 'people' => [['id' => self::OTHER, 'name' => 'Sample Person'], ['id' => self::THIRD, 'name' => 'The Payer']], 'plan' => null]);
        $this->api->answer('GET', $person.'/memberships', 200, self::page([self::membership('MemberMemberMember0001')], 'moreMemberships'));
        $this->api->answer('GET', $person.'/givenRoles', 403, self::refusal('secondFactorNeeded', 'Give your second factor again to see roles.'));
        $this->api->answer('GET', $person.'/messages', 200, self::page([['id' => 'MessageMessageMessag01', 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'bounced', 'test' => false]]));

        $page = $this->get('/admin/people/'.self::OTHER.'?rolesCursor=rolesAt')->assertOk();

        $page->assertSee('Left the door propped open.')->assertSee('Near Twin')->assertSee('The Payer')->assertSee('membership.lapsed')->assertSee('Bounced');
        $page->assertSee('Give your second factor again to see roles.')->assertSee('Assign a membership');
        $page->assertSee('membershipsCursor=moreMemberships', false)->assertSee('rolesCursor=rolesAt', false);
        $this->assertSame(['cursor' => 'rolesAt'], $this->api->callsTo('GET', $person.'/givenRoles')[0]['query']);
        $page->assertDontSee('data-testid="suspensionForm"', false)->assertDontSee('data-testid="correctForms"', false);
        self::assertNothingInline($page);
    }

    public function test_a_person_not_found_is_the_apis_refusal_with_its_status(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/people/'.self::OTHER)->assertNotFound()->assertSee('That was not found.')->assertDontSee('A developer message');
    }

    public function test_what_the_import_source_is_in_charge_of_is_read_only_with_the_reason_and_the_rest_is_entered(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate, PermissionKey::MembersPersonCorrect);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('GET', $path, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'email' => 'kept@example.org']));
        $this->api->answer('PATCH', $path, 200, self::person(self::OTHER, ['inChargeElsewhere' => true]));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/details', [
            'postalAddress' => ['lines' => ['1 Sample Street', '', ''], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => ''],
        ])->assertSessionHas('adminDone', 'The details were saved.');

        $page->assertSee('data-testid="inChargeElsewhere"', false)->assertSee('read-only here');
        $page->assertSee('data-testid="importedDetails"', false)->assertSee('kept@example.org');
        $page->assertDontSee('name="email"', false)->assertDontSee('name="phone"', false)->assertDontSee('<fieldset disabled>', false);
        $page->assertSee('name="postalAddress[city]"', false)->assertSee('name="emergencyContact[name]"', false)->assertSee('Save the details');
        $page->assertSee('data-testid="correctImported"', false)->assertDontSee('Change the name')->assertDontSee('Change the date of birth');
        $this->assertSame([
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199'],
        ], $this->api->callsTo('PATCH', $path)[0]['body'], 'The email address and the phone the import keeps are not sent.');
    }

    public function test_changed_details_are_sent_whole_and_a_refusal_is_shown_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('PATCH', $path, 200, self::person(self::OTHER));
        $this->api->answer('PATCH', $path, 422, self::refusal('inChargeElsewhere', 'The import source is in charge of these details.'));
        $this->api->answer('GET', $path, 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/details', [
            'email' => '',
            'phone' => '+15555550123',
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'],
        ])->assertSessionHas('adminDone', 'The details were saved.');
        $this->post('/admin/people/'.self::OTHER.'/details', ['phone' => '+15555550123'])->assertStatus(303);

        $this->assertSame([
            'email' => null,
            'phone' => '+15555550123',
            'postalAddress' => null,
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'],
        ], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->get('/admin/people/'.self::OTHER)->assertSee('data-code="inChargeElsewhere"', false)->assertSee('The import source is in charge of these details.');
    }

    public function test_the_name_and_the_date_of_birth_are_corrected_where_the_api_allows(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonCorrect);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('PUT', $path.'/name', 200, self::person(self::OTHER, ['name' => 'Right Name']));
        $this->api->answer('PUT', $path.'/dateOfBirth', 200, self::person(self::OTHER));
        $this->api->answer('PUT', $path.'/name', 422, self::refusal('inChargeElsewhere', 'The import source is in charge of the name.'));
        $this->api->answer('GET', $path, 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'Right Name'])->assertSessionHas('adminDone', 'The name was changed.');
        $this->post('/admin/people/'.self::OTHER.'/dateOfBirth', ['dateOfBirth' => ''])->assertSessionHas('adminDone', 'The date of birth was changed.');
        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'Another'])->assertStatus(303);

        $this->assertSame(['name' => 'Right Name'], $this->api->callsTo('PUT', $path.'/name')[0]['body']);
        $this->assertSame(['dateOfBirth' => null], $this->api->callsTo('PUT', $path.'/dateOfBirth')[0]['body']);
        $page = $this->get('/admin/people/'.self::OTHER)->assertSee('The import source is in charge of the name.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_guardian_is_found_on_the_roll_added_and_removed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonList, PermissionKey::MembersGuardianManage);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('GET', $path, 200, self::person(self::OTHER, ['guardians' => [['id' => self::THIRD, 'name' => 'Grown Up']]]));
        $this->api->answer('GET', $path.'/possibleDuplicates', 200, self::page([]));
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::ME, ['name' => 'Found Adult'])]));
        $this->api->answer('PUT', $path.'/guardians/'.self::ME, 204);
        $this->api->answer('PUT', $path.'/guardians/'.self::ME, 422, self::refusal('guardianNotAdult', 'A guardian is an adult on record.'));
        $this->api->answer('DELETE', $path.'/guardians/'.self::THIRD, 204);

        $page = $this->get('/admin/people/'.self::OTHER.'?find=found')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME])->assertSessionHas('adminDone', 'The guardian was added.');
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME])->assertSessionHas('adminRefusal');
        $this->post('/admin/people/'.self::OTHER.'/guardians/'.self::THIRD.'/removal')->assertSessionHas('adminDone', 'The guardian was removed.');

        $this->assertSame(['search' => 'found', 'limit' => '10'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $page->assertSee('Found Adult')->assertSee('Add as guardian')->assertSee('Remove Grown Up as a guardian?');
        $page->assertSee('data-bs-target="#removeGuardian-'.self::THIRD.'"', false);
        $this->assertCount(2, $this->api->callsTo('PUT', $path.'/guardians/'.self::ME));
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/guardians/'.self::THIRD));
    }

    public function test_the_merge_page_shows_both_records_and_asks_whose_sign_in_is_kept(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonMergeWithSignIn);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['name' => 'Kept One', 'signInAddress' => 'kept@example.org']));
        $this->api->answer('GET', self::PEOPLE.'/'.self::THIRD, 200, self::person(self::THIRD, ['name' => 'Merged One']));

        $page = $this->get('/admin/people/'.self::OTHER.'/merges/'.self::THIRD)->assertOk();

        $page->assertSee('Merged One is merged into Kept One.');
        $page->assertSee('name="keepSignInOfPersonId" value="'.self::OTHER.'"', false)->assertDontSee('value="'.self::THIRD.'" required', false);
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_merge_with_no_sign_in_kept_is_merge_people_and_its_refusal_comes_back_to_the_merge(): void
    {
        $this->holding(PermissionKey::MembersPersonMerge);
        $this->api->answer('POST', self::PEOPLE.'/'.self::OTHER.'/merges', 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PEOPLE.'/'.self::OTHER.'/merges', 422, self::refusal('signInOnRecord', 'One of the records has a sign-in: choose whose is kept.'));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionHas('adminDone', 'The records were merged.');
        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/merges/'.self::THIRD);

        $this->assertSame(['mergedPersonId' => self::THIRD], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merges')[0]['body']);
    }

    public function test_a_merge_that_keeps_a_sign_in_is_merge_people_with_sign_in(): void
    {
        $this->holding(PermissionKey::MembersPersonMergeWithSignIn);
        $this->api->answer('POST', self::PEOPLE.'/'.self::OTHER.'/signInMerges', 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD])
            ->assertSessionHas('adminDone', 'The records were merged.');

        $this->assertSame(['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/signInMerges')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merges'));
    }
}
