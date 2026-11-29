<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Controllers\Admin\Roles\ListGivenRoles;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Permissions\PermissionsShown;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\InPlace;

/**
 * The screens of a certification that carries permissions (docs/design.md PRM-3, PRM-5, PRM-7, PRM-8,
 * CERT-2, CERT-4), with the client faked: the section What it gives on its page, with what it opens and
 * what it carries, or that it carries nothing, open to a system admin alone and drawn disabled for anyone
 * else, and within an area what can't be limited to one drawn disabled (its save through the review is
 * CertificationPageTest's); the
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
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certificationHoldings', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/directorySyncs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
    }

    use PermissionsFormAssertions;

    private const string ADMIN = 'system.globalAdmin';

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
        $card = InPlace::part((string) $page->getContent(), ShowCertification::FORM_PART);
        $this->assertStringContainsString('What it gives', $card);
        $this->assertStringContainsString('Opens: Laser cutter, Wood shop.', $card);
        $this->assertStringContainsString('Permissions: Members 3 of 66, within its course.', $card);
        $this->assertTrue(self::permissionBoxes($card)['members.identityCheck.view']['checked'], 'What it carries is ticked in the group of the form.');
        $this->assertStringContainsString('Who may grant it: people who hold these permissions by a role.', $card);
        $page->assertDontSee('editCertificationPermissions', false);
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

        $card = InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::FORM_PART);
        $none = InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::FORM_PART);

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

        $card = InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::FORM_PART);

        $this->assertStringContainsString('Permissions: none.', $card);
        $this->assertStringNotContainsString('Opens:', $card);
        $this->assertStringNotContainsString('Who may grant it', $card);
        $this->assertMatchesRegularExpression('/<fieldset disabled[^>]*data-testid="certificationGivesFields"/', $card, 'Only a system admin sets what it carries.');
    }

    public function test_a_certification_within_an_area_draws_what_cant_be_limited_to_one_disabled_with_its_words(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view', self::ADMIN]);
        $id = A::id('guide');
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('guide', 'Shop steward', ['permissions' => [], 'permissionsWithin' => 'area']));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $limited = array_values(array_filter(self::givableKeys(), static fn (string $key): bool => in_array('area', A::permission($key)['mayBeLimitedTo'] ?? [], true)));
        $this->assertNotSame([], $limited, 'The catalogue holds permissions that can be limited to an area.');

        $boxes = self::permissionBoxes(InPlace::part((string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent(), ShowCertification::FORM_PART));

        foreach ($boxes as $key => $box) {
            if ($key === 'system.globalAdmin') {
                $this->assertSame(PermissionsShown::NOT_ON_A_CERTIFICATION, $box['withheld']);
            } elseif (in_array($key, $limited, true)) {
                $this->assertNull($box['withheld'], $key);
            } else {
                $this->assertSame('Can\'t be limited to an area', $box['withheld'], $key);
            }
        }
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
