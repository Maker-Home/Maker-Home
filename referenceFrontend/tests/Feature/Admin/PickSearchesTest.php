<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Picks\SearchProgramInstructors;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The search pages a line of pills adds from (App\Http\Controllers\Admin\Picks, docs/codingStandards.md,
 * Pages): each lists by name what its set holds, each result marked for the panel and a link back to the
 * form, and a person who may not list the set is told so in the kit's sentence and nothing is asked.
 */
final class PickSearchesTest extends AdminScreenTestCase
{
    public function test_the_certifications_are_searched_by_the_server_and_the_retired_ones_left_out(): void
    {
        $this->signInHolding([PermissionKey::CertificationsCertificationView->value]);
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver'), self::certification('old', 'Old laser', A::MOMENT)]));

        $html = (string) $this->get('/admin/picks/certifications?search=laser')->assertOk()->getContent();

        $this->assertSame('laser', $this->api->callsTo('GET', '/api/v1/certifications')[0]['query']['search'] ?? null);
        $this->assertArrayNotHasKey('retired', $this->api->callsTo('GET', '/api/v1/certifications')[0]['query'], 'The picker asks the list as the API gives it by default, the retired ones left out.');
        $this->assertMatchesRegularExpression('#data-mh-combobox-option data-id="'.A::id('laser').'" data-name="Laser engraver"\s+data-testid="pickResult"#', $html);
        $this->assertStringNotContainsString('Old laser', $html);
        $this->assertStringContainsString('href="http://localhost/admin/picks/add?id='.A::id('laser').'&amp;name=Laser%20engraver"', $html);
    }

    public function test_a_person_who_may_not_list_the_certifications_is_told_so_and_nothing_is_asked(): void
    {
        $this->signInHolding([PermissionKey::EventsProgramView->value]);

        $this->get('/admin/picks/certifications?search=laser')->assertOk()->assertSee('<div class="form-hint" id="pickFind-hint">'.NoPermission::WORDS.'</div>', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certifications'));
    }

    public function test_the_categories_are_matched_by_name(): void
    {
        $this->signInHolding([PermissionKey::EventsProgramView->value]);
        $this->api->respond('GET', '/api/v1/categories', 200, A::list([['id' => A::id('wood'), 'etag' => '"r29e41192719c6c5380eaa09518bf1645"', 'name' => 'Woodworking', 'comingSessionCount' => 0], ['id' => A::id('sewing'), 'etag' => '"rdffc9dc176fdf5ebf3ff9ecbefcc112b"', 'name' => 'Sewing', 'comingSessionCount' => 0]]));

        $html = (string) $this->get('/admin/picks/categories?search=WOOD')->assertOk()->getContent();

        $this->assertStringContainsString('data-name="Woodworking"', $html);
        $this->assertStringNotContainsString('Sewing', $html);
    }

    public function test_the_agreements_are_the_documents_that_sign_matched_by_title(): void
    {
        $this->signInHolding([PermissionKey::EventsProgramView->value, PermissionKey::MessagesDocumentView->value]);
        $signing = ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false];
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::document('rules', 'Shop rules', $signing), self::document('consent', 'Laser consent', $signing), self::document('gone', 'Old rules', $signing, A::MOMENT)]));

        $html = (string) $this->get('/admin/picks/agreements?search=rules')->assertOk()->getContent();

        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/documents')[0]['query']['signing'] ?? null, 'Only the documents that sign are asked for.');
        $this->assertStringContainsString('data-name="Shop rules"', $html);
        $this->assertStringNotContainsString('Laser consent', $html);
        $this->assertStringNotContainsString('Old rules', $html);
    }

    public function test_the_areas_and_the_tools_are_one_list_each_saying_which_it_is(): void
    {
        $this->signInHolding([PermissionKey::AccessAreaView->value, PermissionKey::AccessToolView->value]);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('shop', 'Wood shop'), PlaceScreensTest::area('office', 'Office')]));
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('saw', 'Shop saw')]));

        $html = (string) $this->get('/admin/picks/places?search=shop')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-name="Shop saw"\s+data-type="Tool".*data-name="Wood shop"\s+data-type="Area"#s', $html, 'By name, each saying what it is.');
        $this->assertStringNotContainsString('Office', $html);
    }

    public function test_a_person_who_may_not_list_the_tools_is_told_so_and_nothing_is_asked(): void
    {
        $this->signInHolding([PermissionKey::AccessAreaView->value]);

        $this->get('/admin/picks/places?search=shop')->assertOk()->assertSee(NoPermission::WORDS);

        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/areas'), ...$this->api->callsTo('GET', '/api/v1/tools')]);
    }

    public function test_the_mailing_lists_are_matched_by_name_with_their_recipients_and_those_the_import_keeps_left_out(): void
    {
        $this->signInHolding([PermissionKey::MessagesBroadcastView->value, PermissionKey::MessagesMailingListView->value]);
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('makers', 'Makers', 40), self::mailingList('members', 'Members', 412), self::mailingList('imported', 'Imported makers', 9, 'source')]));

        $html = (string) $this->get('/admin/picks/mailing-lists?search=MAKER')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-id="'.A::id('makers').'" data-name="Makers"\s+data-type="40 recipients"#', $html);
        $this->assertStringNotContainsString('data-name="Members"', $html);
        $this->assertStringNotContainsString('Imported makers', $html, 'A list the import keeps is never added from here.');
    }

    public function test_the_roles_are_matched_by_name(): void
    {
        $this->signInHolding([PermissionKey::SystemRoleView->value]);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('treasurer', 'Treasurer'), A::role('steward', 'Shop steward')]));

        $html = (string) $this->get('/admin/picks/roles?search=stew')->assertOk()->getContent();

        $this->assertStringContainsString('data-id="'.A::id('steward').'" data-name="Shop steward"', $html);
        $this->assertStringNotContainsString('Treasurer', $html);
    }

    public function test_the_areas_alone_are_matched_by_name(): void
    {
        $this->signInHolding([PermissionKey::AccessAreaView->value, PermissionKey::AccessToolView->value]);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('shop', 'Wood shop'), PlaceScreensTest::area('office', 'Office')]));

        $html = (string) $this->get('/admin/picks/areas?search=shop')->assertOk()->getContent();

        $this->assertStringContainsString('data-id="'.A::id('shop').'" data-name="Wood shop"', $html);
        $this->assertStringNotContainsString('Office', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/tools'), 'The tools are not among the areas.');
    }

    public function test_the_system_admins_are_every_holder_of_the_global_admin_permission_matched_by_name(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"rb40a305994ee80a0eab54576f134527f"', 'person' => A::personSummary('first', 'Dana Example'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]], 'pageTwo'));
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"r1171bd101080fc784c41b86d550f50f1"', 'person' => A::personSummary('second', 'Sam Example'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]]));

        $html = (string) $this->get('/admin/picks/global-admins?search=sam')->assertOk()->getContent();

        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/permissions/system.globalAdmin/holders'), 'Every page of the holders is read.');
        $this->assertStringContainsString('data-id="'.A::id('second').'" data-name="Sam Example"', $html);
        $this->assertStringNotContainsString('Dana Example', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'), 'Nobody but the system admins is searched.');
    }

    public function test_the_people_are_searched_on_the_roll_by_the_words_typed(): void
    {
        $this->signInHolding(['members.personList.view', 'members.person.view']);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('sam', 'Sam Example')]));

        $html = (string) $this->get('/admin/picks/people?search=sam')->assertOk()->getContent();

        $this->assertStringContainsString('data-id="'.A::id('sam').'" data-name="Sam Example"', $html);
        $this->assertSame('sam', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search'] ?? null, 'The roll is searched by the words typed.');
    }

    public function test_a_program_s_instructors_are_searched_among_that_program_s_alone_and_a_program_with_none_says_so(): void
    {
        $this->signInHolding(['events.programInstructor.view']);
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program').'/instructors', 200, A::list([
            ['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true],
            ['etag' => '"r7891c37ecae50b56d02402d1089c57ec"', 'person' => A::personSummary('dana', 'Dana Example'), 'active' => true],
        ]));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('empty').'/instructors', 200, A::list([]));

        $html = (string) $this->get('/admin/picks/program-instructors?within='.A::id('program').'&search=blake')->assertOk()->getContent();
        $none = (string) $this->get('/admin/picks/program-instructors?within='.A::id('empty'))->assertOk()->getContent();

        $this->assertStringContainsString('data-id="'.A::id('blake').'" data-name="Blake Example"', $html);
        $this->assertStringNotContainsString('Dana Example', $html);
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/program-instructors?within='.A::id('program').'"', $html, 'The box asks the same program\'s instructors.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'), 'Nobody but the program\'s instructors is searched.');
        $this->assertStringContainsString(SearchProgramInstructors::NONE, $none);
    }

    /**
     * A mailing list as listMailingLists answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  int  $size  Its recipients.
     * @param  string  $inCharge  What keeps it: `system`, or `source` for the import.
     * @return array<string, mixed>
     */
    private static function mailingList(string $word, string $name, int $size, string $inCharge = 'system'): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r0a283d7eafd57568596add29f6308802"', 'name' => $name, 'description' => 'A list.', 'takesSignUps' => false, 'type' => 'subscribed', 'openToPublic' => false,
            'inCharge' => $inCharge, 'size' => $size, 'createdAt' => A::MOMENT,
        ];
    }

    /**
     * A certification as listCertifications answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was retired; null for one in use.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rdb35383489b214fdd142d4b73de3f302"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'removesFromProgramChannel' => false, 'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A document as listDocuments answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  ?array<string, mixed>  $signing  How it is signed; null for one that is not.
     * @param  ?string  $retiredAt  When it was deleted; null for one in use.
     * @return array<string, mixed>
     */
    private static function document(string $word, string $title, ?array $signing, ?string $retiredAt = null): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'description' => '', 'audience' => null, 'audienceInUse' => true, 'inMenu' => true, 'signing' => $signing, 'version' => 1,
            'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => $retiredAt, 'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true]];
    }
}
