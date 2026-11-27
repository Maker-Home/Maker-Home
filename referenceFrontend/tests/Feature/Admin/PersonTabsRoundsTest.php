<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The rounds each tab of a person's page reads in (docs/codingStandards.md, Pages: a page that needs
 * several answers asks for them at once), for a caller who holds every permission and a person whose
 * record says there is something on every card: the read of who is calling first, alone; then the
 * person with the organization; then, once the person is given, every read that needs only the person,
 * the neighbors where the page was opened from the list among them, together; then what needs one of
 * those answers. Each tab is held for a caller who holds every permission and for one who lacks a
 * card's, whose gated read is left out of its round and moved to none other. Each test names every
 * call the tab makes, in order, and each round sent together, so a change that adds a call to a tab, or
 * moves one between rounds, fails here.
 */
final class PersonTabsRoundsTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string RUN = 'RunRunRunRunRunRunRun01';

    public function test_the_overview_reads_the_person_then_its_cards_together_then_what_waits_on_them(): void
    {
        $this->holding(...PermissionKey::cases());
        $until = CarbonImmutable::now('UTC')->modify('+30 days')->format('Y-m-d');
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'hasPhoto' => true, 'privatePhoto' => ['takenAt' => self::at('-3 days'), 'takenBy' => null], 'secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org',
            'roles' => [A::givenRole('membershipRole', 'other', 'Sample Person', 'membership', 'Membership')], 'memberships' => [],
            'included' => ['certificationHoldings' => self::page([CertificationPermissionsScreensTest::holding('guideHolding', 'other', 'Sample Person', 'guide', 'Orientation instructor', $until, null)])],
            'includable' => ['agreements', 'identityChecks', 'certificationHoldings'], 'includeWaiting' => [],
        ]));
        $this->api->answer('GET', self::PERSON.'/neighbors', 200, ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->answer('GET', self::PERSON.'/memberships', 200, self::page([]));
        $this->api->answer('GET', self::PERSON.'/recurringItems', 200, self::page([]));
        $this->api->answerFile('GET', self::PERSON.'/photo', 'photo', 'image/png', 'photo.png');
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', 'private', 'image/png', 'privatePhoto.png');
        $this->api->answer('GET', self::PERSON.'/signInSessions', 200, self::page([]));
        $this->api->answer('GET', self::PERSON.'/personalTokens', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([A::role('membership', 'Membership', ['members.person.view'])]));
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('guide'), 404, self::refusal('notFound', 'There is no such certification.'));
        $this->api->answer('GET', self::PERSON.'/importRefreshes/'.self::RUN, 404, self::refusal('notFound', 'That was not found.'));
        $this->api->answer('GET', '/api/v1/permissions', 200, self::page(A::catalogue()));

        $this->get(self::PAGE.'?from='.rawurlencode('/admin/people').'&memberships=all&refreshRun='.self::RUN)->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET '.self::PERSON.' include',
            'GET /api/v1/organization',
            'GET '.self::PERSON.'/memberships returnTotalSize',
            'GET '.self::PERSON.'/recurringItems',
            'GET '.self::PERSON.'/photo',
            'GET '.self::PERSON.'/privatePhoto',
            'GET '.self::PERSON.'/signInSessions returnTotalSize',
            'GET /api/v1/certifications/'.A::id('guide'),
            'GET /api/v1/roles limit',
            'GET '.self::PERSON.'/importRefreshes/'.self::RUN,
            'GET '.self::PERSON.'/neighbors',
            'GET '.self::PERSON.'/personalTokens returnTotalSize',
            'GET /api/v1/permissions limit',
        ], $this->made());
        $this->assertSame([
            ['readPerson', 'readOrganization'],
            ['listPersonMemberships', 'listPersonRecurringItems', 'readPersonPhoto', 'readPersonPrivatePhoto', 'listSignInSessions', 'readCertification', 'listRoles', 'readPersonImportRefresh', 'readPersonNeighbors'],
            ['listPersonalTokens'],
        ], $this->api->sentTogether);
    }

    public function test_the_access_tab_reads_the_person_then_its_three_cards_together(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/certificationHoldings', 200, self::page([]));
        $this->api->answer('GET', self::PERSON.'/accessCards', 200, self::page([]));
        $this->api->answer('GET', self::PERSON.'/badgeEnrollments', 200, self::page([]));

        $this->get(self::PAGE.'/access')->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET '.self::PERSON,
            'GET /api/v1/organization',
            'GET '.self::PERSON.'/certificationHoldings',
            'GET '.self::PERSON.'/accessCards limit,returnTotalSize',
            'GET '.self::PERSON.'/badgeEnrollments limit,returnTotalSize',
        ], $this->made());
        $this->assertSame([
            ['readPerson', 'readOrganization'],
            ['listPersonCertificationHoldings', 'listAccessCards', 'listBadgeEnrollments'],
        ], $this->api->sentTogether);
    }

    public function test_the_registrations_tab_reads_the_person_then_its_cards_together(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));
        $this->api->answer('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $this->get(self::PAGE.'/registrations')->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET '.self::PERSON,
            'GET /api/v1/organization',
            'GET '.self::PERSON.'/eventRegistrations limit,returnTotalSize,sort',
            'GET '.self::PERSON.'/noShows returnTotalSize',
            'GET /api/v1/registrationBlocks personId',
        ], $this->made());
        $this->assertSame([
            ['readPerson', 'readOrganization'],
            ['listPersonEventRegistrations', 'listPersonNoShows', 'listRegistrationBlocks'],
        ], $this->api->sentTogether);
    }

    public function test_the_messages_tab_reads_the_person_with_the_first_messages_then_the_later_page_it_was_asked_for(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => ['messages' => self::page([])], 'includable' => ['messages'], 'includeWaiting' => []]));
        $this->api->answer('GET', self::PERSON.'/messages', 200, self::page([]));

        $this->get(self::PAGE.'/messages?messagesCursor=pageTwo')->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET '.self::PERSON.' include',
            'GET /api/v1/organization',
            'GET '.self::PERSON.'/messages cursor,limit,returnTotalSize',
        ], $this->made());
        $this->assertSame([['readPerson', 'readOrganization'], ['listPersonMessages']], $this->api->sentTogether);
    }

    public function test_the_activity_tab_reads_the_person_then_the_activity(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/activity', 200, [...self::page([]), 'offeredTypes' => [], 'waitingOnReauthentication' => []]);

        $this->get(self::PAGE.'/activity')->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET '.self::PERSON,
            'GET /api/v1/organization',
            'GET '.self::PERSON.'/activity limit,returnTotalSize',
        ], $this->made());
        $this->assertSame([['readPerson', 'readOrganization'], ['listPersonActivity']], $this->api->sentTogether);
    }

    public function test_a_person_refused_opened_from_the_list_has_no_neighbors_read(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 404, self::refusal('notFound', 'There is no such person.'));

        $this->get(self::PAGE.'?from='.rawurlencode('/admin/people'))->assertNotFound();

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/neighbors'), 'Nothing about a person is read before the person is given.');
        $this->assertSame([['readPerson', 'readOrganization']], $this->api->sentTogether);
    }

    public function test_the_overview_leaves_out_of_its_rounds_each_read_the_caller_may_not_make(): void
    {
        $this->holdingAllBut(PermissionKey::MembersRecurringItemView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersSignInSessionView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org', 'privatePhoto' => ['takenAt' => self::at('-3 days'), 'takenBy' => null]]));
        $this->api->answer('GET', self::PERSON.'/signInSessions', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));

        $this->get(self::PAGE)->assertOk();

        $this->assertSame([['readPerson', 'readOrganization'], ['listSignInSessions']], $this->api->sentTogether, 'The items and the private photo are not read; the tokens wait on the sessions, which are refused.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/personalTokens'));
    }

    public function test_the_access_tab_leaves_out_of_its_round_the_card_the_caller_may_not_see(): void
    {
        $this->holdingAllBut(PermissionKey::AccessAccessCardView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/certificationHoldings', 200, self::page([]));
        $this->api->answer('GET', self::PERSON.'/badgeEnrollments', 200, self::page([]));

        $this->get(self::PAGE.'/access')->assertOk();

        $this->assertSame([['readPerson', 'readOrganization'], ['listPersonCertificationHoldings', 'listBadgeEnrollments']], $this->api->sentTogether);
    }

    public function test_the_registrations_tab_leaves_out_of_its_round_the_card_the_caller_may_not_see(): void
    {
        $this->holdingAllBut(PermissionKey::EventsRegistrationBlockView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));

        $this->get(self::PAGE.'/registrations')->assertOk();

        $this->assertSame([['readPerson', 'readOrganization'], ['listPersonEventRegistrations']], $this->api->sentTogether);
    }

    public function test_the_messages_tab_asks_no_later_page_where_the_person_came_without_the_first(): void
    {
        $this->holdingAllBut(PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $this->get(self::PAGE.'/messages?messagesCursor=pageTwo')->assertOk();

        $this->assertSame([['readPerson', 'readOrganization']], $this->api->sentTogether);
    }

    public function test_the_activity_tab_reads_nothing_after_the_person_for_a_caller_who_may_not_read_the_activity(): void
    {
        $this->holdingAllBut(PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE.'/activity')->assertOk();

        $this->assertSame([['readPerson', 'readOrganization']], $this->api->sentTogether);
    }

    /**
     * Sign a person in who holds every permission but these.
     *
     * @param  PermissionKey  ...$lacking  The permissions they lack.
     */
    private function holdingAllBut(PermissionKey ...$lacking): void
    {
        $this->holding(...array_values(array_filter(PermissionKey::cases(), static fn (PermissionKey $key): bool => ! in_array($key, $lacking, true))));
    }

    /**
     * Every call made, in order, each by its method, its path and the names of its query's fields.
     *
     * @return list<string>
     */
    private function made(): array
    {
        return array_map(static function (array $call): string {
            $fields = array_keys($call['query']);
            sort($fields);

            return trim($call['method'].' '.$call['path'].' '.implode(',', $fields));
        }, $this->api->calls);
    }
}
