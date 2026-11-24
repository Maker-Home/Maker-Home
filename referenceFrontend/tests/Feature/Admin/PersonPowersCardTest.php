<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\MembershipWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The card What they can do on a person's page (docs/design.md PRM-3, PRM-8, CERT-2), with the client
 * faked: one line for each role the person holds, as their record carries it, and for each certification
 * they hold that counts now and carries permissions, as the record's include of their holdings answers
 * it, each with its powers in words and when it was last used; a certification that carries nothing, or
 * that no longer counts, is not listed.
 */
final class PersonPowersCardTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    public function test_each_role_and_each_certification_that_carries_permissions_is_a_line_with_its_powers_and_its_last_use(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView);
        $until = CarbonImmutable::now('UTC')->modify('+30 days')->format('Y-m-d');
        $guide = CertificationPermissionsScreensTest::holding('guideHolding', 'other', 'Sample Person', 'guide', 'Orientation instructor', $until, null);
        $nothing = ['carries' => []] + CertificationPermissionsScreensTest::holding('laserHolding', 'other', 'Sample Person', 'laser', 'Laser cutter', null, null);
        $lapsed = ['state' => 'lapsed'] + CertificationPermissionsScreensTest::holding('oldHolding', 'other', 'Sample Person', 'old', 'Old steward', null, null);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'roles' => [A::givenRole('membershipRole', 'other', 'Sample Person', 'membership', 'Membership', lastUsedAt: self::at('-2 days'))],
            'memberships' => [],
            'included' => ['certificationHoldings' => self::page([$guide, $nothing, $lapsed])], 'includable' => ['certificationHoldings'], 'includeWaiting' => [],
        ]));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([A::role('membership', 'Membership', ['members' => 'edit'], ['members.secondFactor.reset'])]));
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('guide'), 200, [
            'id' => A::id('guide'), 'etag' => self::PERSON_TAG, 'name' => 'Orientation instructor', 'description' => '', 'area' => null, 'validityDays' => 365, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null, 'grantedByHand' => true,
            'removesFromCourseChannel' => false, 'levels' => ['members' => 'view', 'money' => 'none', 'events' => 'none', 'certifications' => 'edit', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'],
            'permissionsApart' => [], 'permissionsWithin' => 'course', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ]);
        $this->api->answer('GET', '/api/v1/permissions', 200, self::page(A::catalogue()));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSeeInOrder(['What they can do', 'Membership (role)', 'Members: Edit; also reset another person', 'Last used',
            'Orientation instructor (certification, counts until '.MembershipWords::day($until).')', 'Members: View, Certifications: Edit, within its course', 'Never used']);
        $page->assertDontSee('Laser cutter (certification')->assertDontSee('Old steward');
        $this->assertSame(['include' => 'agreements,identityChecks,certificationHoldings'], $this->api->callsTo('GET', self::PERSON)[0]['query'], 'The holdings come with the person, in the one call.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/certifications/'.A::id('guide')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certifications/'.A::id('laser')), 'One that carries nothing is not read.');
    }

    public function test_a_roles_line_names_who_gave_it_where_the_record_says_and_only_the_role_where_it_does_not(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'roles' => [
                ['givenBy' => A::personSummary('giver', 'Sample Giver')] + A::givenRole('membershipRole', 'other', 'Sample Person', 'membership', 'Membership'),
                A::givenRole('keyholderRole', 'other', 'Sample Person', 'keyholder', 'Keyholder'),
            ],
            'memberships' => [],
        ]));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([A::role('membership', 'Membership'), A::role('keyholder', 'Keyholder')]));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('<div>Membership (role, given by Sample Giver)</div>', false);
        $page->assertSee('<div>Keyholder (role)</div>', false);
    }

    public function test_where_a_certification_cannot_be_read_its_line_says_its_powers_in_the_holdings_own_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView);
        $guide = ['carries' => ['members.person.identify', 'members.personList.view', 'system.role.view'], 'carriedPermissions' => [
            ['permission' => 'members.person.list', 'summary' => 'List people'], ['permission' => 'system.role.view', 'system.role.mine.view', 'summary' => 'See the roles'],
        ]] + CertificationPermissionsScreensTest::holding('guideHolding', 'other', 'Sample Person', 'guide', 'Orientation instructor', null, null);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'roles' => [], 'memberships' => [],
            'included' => ['certificationHoldings' => self::page([$guide])], 'includable' => ['certificationHoldings'], 'includeWaiting' => [],
        ]));
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('guide'), 404, A::refusal('notFound', 'There is no such certification.'));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('data-testid="powerWords">list people, see the roles</div>', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/permissions'), 'The catalogue is not read for the holding\'s own words.');
    }
}
