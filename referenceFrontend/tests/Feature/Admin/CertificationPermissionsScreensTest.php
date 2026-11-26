<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Controllers\Admin\Roles\ListGivenRoles;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Permissions\PermissionsShown;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\InPlace;

/**
 * The screens of a certification that carries permissions (docs/design.md PRM-3, PRM-5, PRM-7, PRM-8,
 * CERT-2, CERT-4), with the client faked: the card What this certification gives on its page, with what it
 * opens and what it carries, or that it carries nothing; Edit permissions, for a system admin alone and
 * drawn disabled for anyone else; the form, the step that shows the server's preview of what holders would
 * gain and lose, and the save, which goes through the reauthentication with the form's key and redraws the
 * card in place; each refusal of the preview and of the save drawn beside the form in the server's words;
 * the certification's own form drawing the server's refusal of a change only a system admin may make; the
 * guard's refusal of a grant by hand; a person's permissions page and a permission's holders page naming a
 * certification beside the roles; and the report's card of the holdings of certifications that carry
 * permissions, a page at a time.
 */
final class CertificationPermissionsScreensTest extends AdminScreenTestCase
{
    /**
     * The roles the bar of Who has which role offers as its Role filter, none unless a test answers them.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
    }

    use PermissionsFormAssertions;

    private const string ADMIN = 'system.globalAdmin';

    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    public function test_a_certification_that_carries_permissions_says_what_it_opens_what_it_carries_read_only_and_who_may_grant_it(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor', [
            'permissions' => ['members.courseField.edit', 'members.identityCheck.create', 'members.identityCheck.view'], 'permissionsWithin' => 'course',
            'requiredBy' => ['tools' => [['id' => A::id('laser'), 'etag' => self::SAMPLE_TAG, 'name' => 'Laser cutter']], 'areas' => [['id' => A::id('wood'), 'etag' => self::SAMPLE_TAG, 'name' => 'Wood shop']], 'courses' => []],
        ]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/certifications/'.$id);

        self::assertAdminPage($page);
        $card = InPlace::part((string) $page->getContent(), ShowCertification::GIVES);
        $this->assertStringContainsString('What this certification gives', $card);
        $this->assertStringContainsString('Opens: Laser cutter, Wood shop.', $card);
        $this->assertStringContainsString('Permissions: Members 3 of 66, within its course.', $card);
        $this->assertStringContainsString('data-testid="certificationGivesPermissions"', $card);
        $this->assertSame([], self::permissionBoxes($card));
        $this->assertStringNotContainsString('data-testid="certificationGivesAdvanced"', $card);
        $this->assertStringContainsString('Who may grant it: people who hold these permissions by a role.', $card);
        $page->assertSee('href="http://localhost/admin/certifications/'.$id.'/permissions" data-mh-modal data-mh-target="'.ShowCertification::PERMISSIONS_SAVED.'" data-testid="editCertificationPermissions"', false);
    }

    public function test_the_card_names_the_courses_it_is_needed_first_for_and_those_it_lets_you_teach_each_a_link_and_nothing_where_there_are_none(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $id = A::id('guide');
        $course = static fn (string $word, string $name): array => ['id' => A::id($word), 'etag' => self::SAMPLE_TAG, 'name' => $name];
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor', [
            'requiredBy' => ['tools' => [], 'areas' => [], 'courses' => [$course('advanced', 'Advanced laser'), $course('engrave', 'Engraving')]],
            'instructorCourses' => [$course('orientation', 'Orientation')],
        ]));
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor', [
            'requiredBy' => ['tools' => [], 'areas' => [], 'courses' => []], 'instructorCourses' => null,
        ]));

        $card = InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::GIVES);
        $none = InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::GIVES);

        $this->assertStringContainsString('data-testid="certificationNeededFirstFor">Needed first for: <a href="http://localhost/admin/courses/'.A::id('advanced').'">Advanced laser</a>, <a href="http://localhost/admin/courses/'.A::id('engrave').'">Engraving</a>.</p>', $card);
        $this->assertStringContainsString('data-testid="certificationLetsYouTeach">Lets you teach: <a href="http://localhost/admin/courses/'.A::id('orientation').'">Orientation</a>.</p>', $card);
        $this->assertStringNotContainsString('Needed first for', $none);
        $this->assertStringNotContainsString('Lets you teach', $none);
    }

    public function test_one_that_carries_nothing_says_so_and_edit_permissions_is_drawn_disabled_for_anyone_but_a_system_admin(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'system.role.view']);
        $id = A::id('laser');
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser cutter'));

        $card = InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::GIVES);

        $this->assertStringContainsString('Permissions: none.', $card);
        $this->assertStringNotContainsString('Opens:', $card);
        $this->assertStringNotContainsString('Who may grant it', $card);
        InPlace::assertDisabledIn($card, 'editCertificationPermissions');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/permissions'), 'It carries no extra permission to name.');
    }

    public function test_the_form_draws_within_above_the_permissions_and_all_permissions_disabled_with_its_words(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor', ['permissions' => ['members.person.view']]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $form = $this->get('/admin/certifications/'.$id.'/permissions')->assertOk();

        $html = (string) $form->getContent();
        $form->assertSee('data-mh-modal-body', false)->assertSeeInOrder(['Edit permissions of Orientation instructor', 'Within', 'Everywhere', 'Its area', 'Its course', 'data-testid="certificationPermissionsGrid"', 'Review the change'], false);
        $form->assertSee('name="within" value="everywhere" checked', false)->assertSee('name="idempotencyKey"', false)->assertSee('data-testid="certificationPermissionsGridAdvanced"', false);
        self::assertEveryBoxIsAPermissionByItsWords($html, self::givableKeys());
        $boxes = self::permissionBoxes($html);
        $this->assertTrue($boxes['members.person.view']['checked']);
        $this->assertNull($boxes['events.event.publish']['withheld'], 'Everywhere limits nothing.');
        $this->assertSame(PermissionsShown::NOT_ON_A_CERTIFICATION, $boxes['system.globalAdmin']['withheld']);
    }

    public function test_a_certification_within_an_area_draws_what_cant_be_limited_to_one_disabled_with_its_words_and_sends_what_can(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Shop steward', ['permissions' => [], 'permissionsWithin' => 'area']));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $limited = array_values(array_filter(self::givableKeys(), static fn (string $key): bool => in_array('area', A::permission($key)['mayBeLimitedTo'] ?? [], true)));
        $this->assertNotSame([], $limited, 'The catalogue holds permissions that can be limited to an area.');

        $boxes = self::permissionBoxes((string) $this->get('/admin/certifications/'.$id.'/permissions')->assertOk()->getContent());

        foreach ($boxes as $key => $box) {
            if ($key === 'system.globalAdmin') {
                $this->assertSame(PermissionsShown::NOT_ON_A_CERTIFICATION, $box['withheld']);
            } elseif (in_array($key, $limited, true)) {
                $this->assertNull($box['withheld'], $key);
            } else {
                $this->assertSame('Can\'t be limited to an area', $box['withheld'], $key);
            }
        }
        $sent = ['permissions' => [$limited[0]], 'within' => 'area', 'withinDrawn' => '1', 'idempotencyKey' => str_repeat('a', 32), 'etag' => self::TAG];
        $this->api->answer('POST', '/api/v1/certifications/'.$id.'/permissions/preview', 200, ['holdersNow' => 0, 'gained' => [$limited[0]], 'lost' => []]);
        $this->post('/admin/certifications/'.$id.'/permissions/review', $sent)->assertOk();
        $this->assertSame(['permissions' => [$limited[0]], 'within' => 'area'], $this->api->callsTo('POST', '/api/v1/certifications/'.$id.'/permissions/preview')[0]['body']);
    }

    public function test_the_step_before_saving_lists_what_holders_would_gain_and_lose_by_area_row_and_permission(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor', ['permissions' => ['members.personList.view']]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $sent = ['permissions' => ['certifications.certificationHolding.view', 'members.identityCheck.view', 'system.role.view'], 'within' => 'course', 'withinDrawn' => '1', 'idempotencyKey' => str_repeat('a', 32), 'etag' => self::TAG];
        $this->api->answer('POST', '/api/v1/certifications/'.$id.'/permissions/preview', 200, ['holdersNow' => 3, 'gained' => ['certifications.certificationHolding.view', 'members.identityCheck.view'], 'lost' => ['members.personList.view']]);

        $review = $this->post('/admin/certifications/'.$id.'/permissions/review', $sent)->assertOk();

        $review->assertSee('data-mh-modal-body', false)->assertSee('3 people hold this now.');
        $review->assertSeeInOrder(['data-testid="permissionsGained"', 'data-testid="permissionsGainedArea-members"', A::permission('members.identityCheck.view')['words'], 'data-testid="permissionsGainedArea-certifications"', A::permission('certifications.certificationHolding.view')['words'], 'data-testid="permissionsLost"', A::permission('members.personList.view')['words']], false);
        $review->assertSeeInOrder(['data-testid="certificationPermissionsDropped"', 'Not kept, since they can&#039;t be limited to a course:', A::permission('system.role.view')['words']], false);
        $review->assertSee('Permissions: Members 1 of 66, Certifications 1 of 8, within its course.');
        $review->assertSee('action="http://localhost/admin/certifications/'.$id.'/permissions"', false)->assertSee('name="_method" value="PUT"', false);
        $review->assertSee('name="idempotencyKey" value="'.str_repeat('a', 32).'"', false)->assertSee('name="within" value="course"', false);
        $review->assertSee('<input type="hidden" name="permissions[]" value="members.identityCheck.view">', false)->assertDontSee('<input type="hidden" name="permissions[]" value="system.role.view">', false);
        $this->assertSame(['permissions' => ['certifications.certificationHolding.view', 'members.identityCheck.view'], 'within' => 'course'], $this->api->callsTo('POST', '/api/v1/certifications/'.$id.'/permissions/preview')[0]['body'], 'What the reach can\'t carry is not sent.');
    }

    public function test_save_sends_the_set_with_the_forms_key_through_the_reauthentication_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $page = 'http://localhost/admin/certifications/'.$id;
        $carrying = self::certification('guide', 'Orientation instructor', ['permissions' => ['members.identityCheck.view'], 'permissionsWithin' => 'course']);
        $input = ['permissions' => ['members.identityCheck.view'], 'within' => 'course', 'withinDrawn' => '1', 'idempotencyKey' => str_repeat('b', 32), 'etag' => self::TAG];
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $this->sendThroughReauthentication('PUT', '/api/v1/certifications/'.$id.'/permissions', 200, $carrying, '/admin/certifications/'.$id.'/permissions', 'PUT', '/admin/certifications/'.$id.'/permissions',
            $input, 'setCertificationPermissions', ['certificationId' => $id])->assertRedirect($page);

        $sent = $this->api->callsTo('PUT', '/api/v1/certifications/'.$id.'/permissions');
        $this->assertSame(['permissions' => ['members.identityCheck.view'], 'within' => 'course'], $sent[1]['body']);
        $this->assertSame(str_repeat('b', 32), $sent[1]['headers']['Idempotency-Key'] ?? null, 'The sending after the reauthentication carries the form\'s key.');
        $this->api->answer('PUT', '/api/v1/certifications/'.$id.'/permissions', 200, $carrying);
        $this->call('PUT', '/admin/certifications/'.$id.'/permissions', $input, [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, $carrying);
        $after = $this->get($page, InPlace::read(ShowCertification::GIVES))->assertOk();
        $this->assertStringContainsString('Permissions: Members 1 of 66, within its course.', InPlace::part((string) $after->getContent(), ShowCertification::GIVES));
        $after->assertSee('data-mh-notice data-testid="done">The permissions of Orientation instructor were saved.</div>', false);
    }

    public function test_each_refusal_of_the_preview_and_of_the_save_is_drawn_beside_the_form_and_an_unsure_answer_keeps_the_key(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $form = '/admin/certifications/'.$id.'/permissions';
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor'));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $input = ['permissions' => ['access.area.edit'], 'within' => 'area', 'withinDrawn' => '1', 'idempotencyKey' => str_repeat('c', 32), 'etag' => self::TAG];
        $refusals = [
            ['limitNotAllowed', 'Only a certification managed from an area can carry permissions within its area.'],
            ['ownRoles', 'You can\'t give a certification a permission you don\'t hold.'],
        ];
        foreach ($refusals as [$code, $words]) {
            $this->api->answer('POST', '/api/v1/certifications/'.$id.'/permissions/preview', 422, A::refusal($code, $words));
        }
        foreach ($refusals as [, $words]) {
            $answer = $this->post($form.'/review', $input);
            $this->assertBackWithRefusal($answer, $form, $words);
        }
        $this->post($form.'/review', $input)->assertRedirect($form);
        $back = $this->get($form)->assertSee('name="within" value="area" checked', false);
        $this->assertTrue(self::permissionBoxes((string) $back->getContent())['access.area.edit']['checked']);
        $this->api->answer('PUT', '/api/v1/certifications/'.$id.'/permissions', 422, A::refusal('limitNotAllowed', 'Only a course\'s instructor certification can carry permissions within its course.'));
        $this->api->answer('PUT', '/api/v1/certifications/'.$id.'/permissions', 503, A::refusal('unavailable', 'The member system did not answer in time.'));
        $this->assertBackWithRefusal($this->put($form, $input), $form, 'Only a course\'s instructor certification can carry permissions within its course.');
        $this->put($form, $input)->assertRedirect($form);
        $this->get($form)->assertSee('name="idempotencyKey" value="'.str_repeat('c', 32).'"', false);
    }

    public function test_the_certifications_own_form_draws_the_servers_refusal_of_a_change_only_a_system_admin_may_make(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $id = A::id('guide');
        $this->api->answer('PATCH', '/api/v1/certifications/'.$id, 403, A::refusal('permissionMissing', 'You can\'t change how long Orientation instructor lasts: it carries permissions, so a system admin changes it.', permission: self::ADMIN));
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Orientation instructor', ['permissions' => ['members.person.view']]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));

        $answer = $this->from('/admin/certifications/'.$id.'/edit')->patch('/admin/certifications/'.$id, ['name' => 'Orientation instructor', 'validityDays' => '400', 'drawnValidityDays' => '', 'etag' => self::TAG]);

        $this->assertBackWithRefusal($answer, '/admin/certifications/'.$id.'/edit', 'You can\'t change how long Orientation instructor lasts: it carries permissions, so a system admin changes it.');
    }

    public function test_the_guards_refusal_of_a_grant_is_drawn_on_the_grant_form_in_the_servers_words(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'certifications.certification.view', 'certifications.certificationHolding.create']);
        $personId = A::id('ada');
        $words = 'You can\'t grant Orientation instructor: it carries permissions you don\'t hold by a role. A person who holds them by a role, or a system admin, can grant it.';
        $this->api->answer('POST', '/api/v1/people/'.$personId.'/certificationHoldings', 422, A::refusal('permissionNotHeld', $words));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('ada', 'Ada Member'));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([self::certification('guide', 'Orientation instructor')]));

        $answer = $this->call('POST', '/admin/people/'.$personId.'/certifications', ['certificationId' => A::id('guide'), 'note' => 'Checked.', 'idempotencyKey' => str_repeat('d', 32)], [], [], InPlace::fromModal('http://localhost/admin/people/'.$personId.'/access'));

        $this->assertBackWithRefusal($answer, '/admin/people/'.$personId.'/certifications/new', $words);
    }

    public function test_a_persons_permissions_page_and_a_permissions_holders_page_name_a_certification_beside_the_roles(): void
    {
        $this->signInHolding(['system.role.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
        $personId = A::id('eli');
        $until = CarbonImmutable::now('UTC')->modify('+30 days')->format('Y-m-d');
        $certification = ['certificationId' => A::id('guide'), 'name' => 'Orientation instructor', 'within' => 'course', 'countsUntil' => $until, 'lastUsedAt' => null];
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('eli', 'Eli Sample'));
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([
            ['certifications' => [$certification], 'roles' => [], 'limitedTo' => []] + A::personPermission('members.personList.view'),
        ]));

        $person = $this->get('/admin/roles/people/'.$personId)->assertOk();

        $person->assertSee('data-testid="personHeld-members-personList-viewAside">From Orientation instructor (certification, counts until '.MembershipWords::day($until).'), within its course<', false);

        $this->api->answer('GET', '/api/v1/permissions/members.personList.view/holders', 200, A::list([
            ['etag' => self::SAMPLE_TAG, 'person' => A::personSummary('eli', 'Eli Sample'), 'roles' => [A::roleSummary('front', 'Front desk')], 'certifications' => [['countsUntil' => null, 'within' => 'everywhere'] + $certification], 'limitedTo' => []],
        ]));

        $holders = $this->get('/admin/roles/permissions/members.personList.view')->assertOk();

        $holders->assertSeeInOrder(['Person', 'From', 'Eli Sample', 'Front desk', 'Orientation instructor (certification, does not expire)']);
        $holders->assertDontSee('within its');
    }

    public function test_the_report_lists_the_holdings_of_certifications_that_carry_permissions_ten_at_a_time(): void
    {
        $this->signInHolding(['system.role.view', 'certifications.certificationHolding.view']);
        $until = CarbonImmutable::now('UTC')->modify('+30 days')->format('Y-m-d');
        $this->api->fallback('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/certificationHoldings', 200, A::list([
            self::holding('eliGuide', 'eli', 'Eli Sample', 'guide', 'Orientation instructor', $until, A::MOMENT),
            self::holding('rayGuide', 'ray', 'Ray Sample', 'guide', 'Orientation instructor', null, null),
        ], 'nextPage'));
        $this->api->answer('GET', '/api/v1/certificationHoldings', 200, A::list([self::holding('zoeGuide', 'zoe', 'Zoe Sample', 'guide', 'Orientation instructor', null, null)]));

        $page = $this->get('/admin/roles/holdings')->assertOk();

        $card = InPlace::part((string) $page->getContent(), 'certificationHoldingsList');
        $this->assertStringContainsString('Certifications that carry permissions', $card);
        $this->assertMatchesRegularExpression('#Eli Sample.*Orientation instructor.*'.preg_quote(MembershipWords::day($until), '#').'.*Ray Sample.*Does not expire.*Not used yet#s', $card);
        $this->assertSame(['carriesPermissions' => 'true', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/certificationHoldings')[0]['query']);
        $this->assertStringContainsString(ListGivenRoles::CERTIFICATION_HOLDINGS_CURSOR.'=nextPage', $card, 'Its pager reads the next ten.');

        $next = $this->get('/admin/roles/holdings?'.ListGivenRoles::CERTIFICATION_HOLDINGS_CURSOR.'=nextPage', InPlace::read('certificationHoldingsList'))->assertOk();

        $this->assertStringContainsString('Zoe Sample', InPlace::part((string) $next->getContent(), 'certificationHoldingsList'));
        $this->assertSame(['carriesPermissions' => 'true', 'cursor' => 'nextPage', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/certificationHoldings')[1]['query']);
    }

    /**
     * A certification as the API answers it: granted by hand, managed from no area, never expiring,
     * carrying nothing.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, array $fields = []): array
    {
        return $fields + [
            'id' => A::id($word), 'etag' => self::SAMPLE_TAG, 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'permissions' => [], 'permissionsWithin' => 'everywhere',
            'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A current holding as the API answers it to a caller who may see the holder's roles, carrying one permission.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $personWord  The word of the holder's id.
     * @param  string  $personName  The holder's name.
     * @param  string  $certificationWord  The word of the certification's id.
     * @param  string  $certificationName  The certification's name.
     * @param  ?string  $until  Its last day; null where it never expires.
     * @param  ?string  $lastUsedAt  Its last use; null for never.
     * @return array<string, mixed>
     */
    public static function holding(string $word, string $personWord, string $personName, string $certificationWord, string $certificationName, ?string $until, ?string $lastUsedAt): array
    {
        return [
            'id' => A::id($word), 'etag' => self::SAMPLE_TAG, 'person' => A::personSummary($personWord, $personName), 'certification' => ['id' => A::id($certificationWord), 'etag' => self::SAMPLE_TAG, 'name' => $certificationName],
            'state' => 'current', 'validFrom' => CarbonImmutable::now('UTC')->modify('-1 year')->format('Y-m-d'), 'validUntil' => $until,
            'renewableFrom' => null, 'renewableUntil' => null, 'documents' => [],
            'lastGrant' => ['id' => A::id($word.'Grant'), 'etag' => self::SAMPLE_TAG, 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => A::MOMENT, 'periodStartsOn' => CarbonImmutable::now('UTC')->modify('-1 year')->format('Y-m-d'), 'sourceEvent' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'lastUsedAt' => $lastUsedAt, 'carries' => ['members.person.identify', 'members.personList.view'],
        ];
    }
}
