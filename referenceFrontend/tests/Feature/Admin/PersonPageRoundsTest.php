<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\PersonSections;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\ItemAnswers as I;

/**
 * The rounds an admin's page of a person reads in (docs/codingStandards.md, Pages: a page that needs
 * several answers asks for them at once): the read of who is calling first, alone; then the person with
 * the organization; then, once the person is given, every read of every section the caller may open that
 * needs only the person, the neighbors where the page was opened from the list among them, together; then
 * what needs one of those answers (Billing's lists and memberships once the account is given, the
 * personal tokens once the sessions are shown); then the plan of a membership with free months left. The
 * page is held for a caller who holds every permission, for one who lacks each section's permissions in
 * turn, whose section's reads are left out of every round, for a person refused, after whom nothing is
 * read, and for an account refused, after which none of Billing's lists is read. Each test names every
 * call the page makes, in order, and each round sent together, so a change that adds a call, or moves one
 * between rounds, fails here. The section's tests hold what each read draws.
 */
final class PersonPageRoundsTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string RUN = 'RunRunRunRunRunRunRun01';

    /** The rounds of the Overview's reads of a person whose record says there is something on every card. */
    private const array OVERVIEW = ['listPersonMemberships', 'listPersonRecurringItems', 'readPersonPhoto', 'readPersonPrivatePhoto', 'listSignInSessions', 'readCertification', 'listRoles', 'readPersonImportRefresh'];

    /** Billing's first read, then its lists with the membership billed, once the account is given. */
    private const array BILLING_LISTS = ['listPersonPaymentMethods', 'listPersonInvoices', 'listPersonPayments', 'listPersonRecoveryCases', 'readMembership'];

    /** The reads of the Access section. */
    private const array ACCESS = ['listPersonCertificationHoldings', 'listAccessCards', 'listBadgeEnrollments'];

    /** The reads a person makes of their own page by relationship alone, after the person and the organization. */
    private const array RELATIONSHIP_READS = [
        'GET /api/v1/people/'.self::ME.'/recurringItems limit',
        'GET /api/v1/people/'.self::ME.'/account',
        'GET /api/v1/people/'.self::ME.'/certificationHoldings',
        'GET /api/v1/people/'.self::ME.'/accessCards limit,returnTotalSize',
        'GET /api/v1/people/'.self::ME.'/badgeEnrollments limit,returnTotalSize',
        'GET /api/v1/people/'.self::ME.'/eventRegistrations limit,returnTotalSize,sort',
        'GET /api/v1/people/'.self::ME.'/paymentMethods',
        'GET /api/v1/people/'.self::ME.'/invoices limit',
        'GET /api/v1/people/'.self::ME.'/payments limit',
        'GET /api/v1/people/'.self::ME.'/recoveryCases limit,standing',
    ];

    /** The reads of the Registrations section. */
    private const array REGISTRATIONS = ['listPersonEventRegistrations', 'listPersonNoShows', 'listRegistrationBlocks'];

    public function test_the_page_reads_the_person_then_every_sections_reads_together_then_what_waits_on_them(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->scriptEverySection();

        $this->get(self::PAGE.'?from='.rawurlencode('/admin/people').'&memberships=all&refreshRun='.self::RUN.'&messagesCursor=pageTwo')->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET '.self::PERSON.' include',
            'GET /api/v1/organization',
            'GET '.self::PERSON.'/memberships returnTotalSize',
            'GET '.self::PERSON.'/recurringItems limit',
            'GET '.self::PERSON.'/photo',
            'GET '.self::PERSON.'/privatePhoto',
            'GET '.self::PERSON.'/signInSessions returnTotalSize',
            'GET /api/v1/certifications/'.A::id('guide'),
            'GET /api/v1/roles limit',
            'GET '.self::PERSON.'/importRefreshes/'.self::RUN,
            'GET '.self::PERSON.'/account',
            'GET '.self::PERSON.'/certificationHoldings',
            'GET '.self::PERSON.'/accessCards limit,returnTotalSize',
            'GET '.self::PERSON.'/badgeEnrollments limit,returnTotalSize',
            'GET '.self::PERSON.'/eventRegistrations limit,returnTotalSize,sort',
            'GET '.self::PERSON.'/noShows returnTotalSize',
            'GET /api/v1/registrationBlocks personId',
            'GET '.self::PERSON.'/messages cursor,limit,returnTotalSize',
            'GET '.self::PERSON.'/activity limit,returnTotalSize',
            'GET '.self::PERSON.'/neighbors',
            'GET '.self::PERSON.'/paymentMethods',
            'GET '.self::PERSON.'/invoices limit',
            'GET '.self::PERSON.'/payments limit',
            'GET '.self::PERSON.'/recoveryCases limit,standing',
            'GET /api/v1/memberships/'.A::id('membership'),
            'GET '.self::PERSON.'/personalTokens returnTotalSize',
            'GET /api/v1/plans/'.A::id('plan'),
            'GET /api/v1/permissions limit',
        ], $this->made());
        $this->assertSame([
            ['readPerson', 'readOrganization'],
            [...self::OVERVIEW, 'readAccount', ...self::ACCESS, ...self::REGISTRATIONS, 'listPersonMessages', 'listPersonActivity', 'readPersonNeighbors'],
            [...self::BILLING_LISTS, 'listPersonalTokens'],
            ['readPlan'],
        ], $this->api->sentTogether);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/recurringItems'), 'The Overview\'s Items card and Billing draw one read of the items.');
    }

    /**
     * Each section the caller may not open, by the permissions that open it, and the reads it no longer
     * makes in the second round, with whether Billing's later rounds go too, and the paths it reads, none of
     * which is called.
     *
     * @return array<string, array{0: list<PermissionKey>, 1: list<string>, 2: bool, 3: list<string>}>
     */
    public static function closedSections(): array
    {
        return [
            'Billing' => [[PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView], ['readAccount'], true, ['/account', '/paymentMethods', '/invoices', '/payments', '/recoveryCases']],
            'Access' => [[PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView, PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView], self::ACCESS, false, ['/certificationHoldings', '/accessCards', '/badgeEnrollments']],
            'Registrations' => [[PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView], self::REGISTRATIONS, false, ['/eventRegistrations', '/noShows']],
            'Messages' => [[PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView], ['listPersonMessages'], false, ['/messages']],
            'Activity' => [[PermissionKey::MembersActivityView, PermissionKey::SystemAuditEntryView], ['listPersonActivity'], false, ['/activity']],
        ];
    }

    /**
     * @param  list<PermissionKey>  $lacking  The permissions that open the section.
     * @param  list<string>  $notRead  The reads of the section.
     * @param  list<string>  $paths  The ends of the paths the section reads.
     */
    #[DataProvider('closedSections')]
    public function test_a_section_the_caller_may_not_open_has_none_of_its_reads_made(array $lacking, array $notRead, bool $billing, array $paths): void
    {
        $this->holdingAllBut(...$lacking);
        // The Messages section is closed where the read gives no contact details, and then no photo is shown.
        $messages = $notRead === ['listPersonMessages'];
        $this->scriptEverySection(without: $messages ? ['contactPoints'] : []);

        // The address carries every section's own fields, so a closed section's cursors are held to read nothing too.
        $this->get(self::PAGE.'?memberships=all&refreshRun='.self::RUN.'&messagesCursor=pageTwo&types=scan&activityCursor=old&accessCardsCursor=two'
            .'&phonesCursor=two&registrationsCursor=two&noShowsCursor=two&confirmActivity=1')->assertOk();

        foreach ($paths as $path) {
            $this->assertSame([], array_values(array_filter($this->made(), static fn (string $call): bool => str_starts_with($call, 'GET '.self::PERSON.$path.' ') || $call === 'GET '.self::PERSON.$path)), $path.' is not read.');
        }
        if ($notRead === self::REGISTRATIONS) {
            $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrationBlocks'));
        }
        $all = [...self::OVERVIEW, 'readAccount', ...self::ACCESS, ...self::REGISTRATIONS, 'listPersonMessages', 'listPersonActivity'];
        $rounds = [['readPerson', 'readOrganization'], array_values(array_diff($all, $notRead, $messages ? ['readPersonPhoto'] : []))];
        $rounds[] = $billing ? ['listPersonalTokens'] : [...self::BILLING_LISTS, 'listPersonalTokens'];
        if (! $billing) {
            $rounds[] = ['readPlan'];
        }
        $this->assertSame($rounds, $this->api->sentTogether);
    }

    public function test_a_caller_who_opens_sections_by_relationship_alone_has_their_reads_made_and_no_other(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->answerOtherSections(self::ME);
        $this->api->answer('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME));

        $html = (string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent();

        $me = '/api/v1/people/'.self::ME;
        $this->assertSame(['GET /api/v1/tokens/current', 'GET '.$me.' include', 'GET /api/v1/organization', ...self::RELATIONSHIP_READS], $this->made(), 'The person themselves opens what the record is theirs for, and nothing else is read.');
        $this->assertStringNotContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::BILLING), 'Their own billing opens to them by relationship.');
        $this->assertStringContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::ACTIVITY), 'No relationship gives the activity.');
    }

    public function test_the_fields_the_organization_defines_are_read_with_the_other_sections_once_the_person_gives_a_class_of_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonEdit);
        $this->answerOtherSections(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['profileFields' => [['fieldKey' => 'pronouns', 'name' => 'Pronouns', 'type' => 'text', 'value' => 'they/them']]]));
        $this->api->answer('GET', '/api/v1/profileFields', 200, self::page([]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk();
        $given = $this->api->sentTogether;
        $this->api->sentTogether = [];
        $this->get(self::PAGE)->assertOk();

        $this->assertSame(['readPerson', 'readOrganization'], $given[0]);
        $this->assertContains('listProfileFields', $given[1], 'The fields are read in the round after the person, with the sections\' reads.');
        $this->assertNotContains('listProfileFields', array_merge(...$this->api->sentTogether), 'A person whose read gives no class of them has none read.');
    }

    public function test_a_person_refused_has_nothing_read_after_the_person(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 404, self::refusal('notFound', 'There is no such person.'));

        $this->get(self::PAGE.'?from='.rawurlencode('/admin/people').'&memberships=all&messagesCursor=pageTwo')->assertNotFound();

        $this->assertSame(['GET /api/v1/tokens/current', 'GET '.self::PERSON.' include', 'GET /api/v1/organization'], $this->made(), 'Nothing about a person is read before the person is given.');
        $this->assertSame([['readPerson', 'readOrganization']], $this->api->sentTogether);
    }

    public function test_an_account_refused_has_none_of_billings_lists_read_and_the_rest_of_the_page_stands(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON.'/account', 404, self::refusal('notFound', 'There is no such account.'));
        $this->scriptEverySection();

        $html = (string) $this->get(self::PAGE.'?memberships=all&refreshRun='.self::RUN.'&messagesCursor=pageTwo')->assertOk()->getContent();

        foreach (['paymentMethods', 'invoices', 'payments', 'recoveryCases'] as $list) {
            $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/'.$list), $list.' is read only once the account is given.');
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/memberships/'.A::id('membership')));
        $this->assertSame([['readPerson', 'readOrganization'], [...self::OVERVIEW, 'readAccount', ...self::ACCESS, ...self::REGISTRATIONS, 'listPersonMessages', 'listPersonActivity'], ['listPersonalTokens']], $this->api->sentTogether);
        $this->assertStringContainsString('There is no such account.', $html);
        $this->assertStringContainsString('data-testid="accessCards"', $html, 'The other sections stand.');
    }

    public function test_the_overview_leaves_out_of_its_rounds_each_read_the_caller_may_not_make(): void
    {
        $this->holdingAllBut(PermissionKey::MembersRecurringItemView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersSignInSessionView);
        $this->answerOtherSections(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org', 'privatePhoto' => ['takenAt' => self::at('-3 days'), 'takenBy' => null]]));
        $this->api->answer('GET', self::PERSON.'/signInSessions', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));

        $this->get(self::PAGE)->assertOk();

        $this->assertSame(['listSignInSessions', 'readAccount'], array_slice($this->api->sentTogether[1], 0, 2), 'The private photo is not read; the items are read by Billing alone, once the account is given.');
        $this->assertContains('listPersonRecurringItems', $this->api->sentTogether[2]);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/personalTokens'), 'The tokens wait on the sessions, which are refused.');
    }

    public function test_the_access_section_leaves_out_of_its_round_the_card_the_caller_may_not_see(): void
    {
        $this->holdingAllBut(PermissionKey::AccessAccessCardView);
        $this->answerOtherSections(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk();

        $this->assertNotContains('listAccessCards', array_merge(...$this->api->sentTogether));
        $this->assertContains('listBadgeEnrollments', $this->api->sentTogether[1]);
    }

    public function test_the_registrations_section_leaves_out_of_its_round_the_card_the_caller_may_not_see(): void
    {
        $this->holdingAllBut(PermissionKey::EventsRegistrationBlockView);
        $this->answerOtherSections(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk();

        $this->assertSame([], array_intersect(['listPersonNoShows', 'listRegistrationBlocks'], array_merge(...$this->api->sentTogether)));
        $this->assertContains('listPersonEventRegistrations', $this->api->sentTogether[1]);
    }

    public function test_the_messages_section_asks_no_later_page_where_the_person_came_without_the_first(): void
    {
        $this->holdingAllBut(PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView);
        $this->answerOtherSections(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $this->get(self::PAGE.'?messagesCursor=pageTwo')->assertOk();

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/messages'));
    }

    public function test_the_activity_section_reads_nothing_for_a_caller_who_may_not_read_the_activity(): void
    {
        $this->holdingAllBut(PermissionKey::MembersActivityView);
        $this->answerOtherSections(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk();

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/activity'));
    }

    /**
     * Script a person whose record says there is something on every card of every section, a membership
     * billed to them with free months left, and every section's reads, each once.
     *
     * @param  list<string>  $without  Fields of the person the read does not give.
     */
    private function scriptEverySection(array $without = []): void
    {
        $this->api->answer('GET', self::PERSON, 200, array_diff_key(self::person(self::OTHER, [
            'etag' => '"r48056cc0ae104abc675a590c6250ffcd"',
            'hasPhoto' => true, 'privatePhoto' => ['takenAt' => self::at('-3 days'), 'takenBy' => null], 'secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org',
            'roles' => [A::givenRole('membershipRole', 'other', 'Sample Person', 'membership', 'Membership')], 'memberships' => [],
            'included' => ['certificationHoldings' => self::guideHoldings(), 'messages' => self::page([])],
            'includable' => ['agreements', 'identityChecks', 'certificationHoldings', 'messages'], 'includeWaiting' => [],
        ]), array_flip($without)));
        $this->api->answer('GET', self::PERSON.'/neighbors', 200, ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->answer('GET', self::PERSON.'/memberships', 200, self::page([]));
        $this->api->answerFile('GET', self::PERSON.'/photo', 'photo', 'image/png', 'photo.png');
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', 'private', 'image/png', 'privatePhoto.png');
        $this->api->answer('GET', self::PERSON.'/signInSessions', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([A::role('membership', 'Membership', ['members.person.view'])]));
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('guide'), 404, self::refusal('notFound', 'There is no such certification.'));
        $this->api->answer('GET', self::PERSON.'/importRefreshes/'.self::RUN, 404, self::refusal('notFound', 'That was not found.'));
        $this->api->answer('GET', self::PERSON.'/account', 200, [...M::account(), 'personId' => self::OTHER, 'etag' => '"r30f2ddd827003157df4dfcd5bbb8b349"', 'things' => [B::billedThing()]]);
        $this->api->answer('GET', '/api/v1/memberships/'.A::id('membership'), 200, ['freeMonthsLeft' => 2] + B::membership());
        $this->api->answer('GET', '/api/v1/plans/'.A::id('plan'), 200, I::plan('plan', 'Sample Plan'));
        $this->api->answer('GET', self::PERSON.'/messages', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/permissions', 200, self::page(A::catalogue()));
        $this->answerOtherSections(self::OTHER);
    }

    /**
     * The person's holdings, one of a certification that carries permissions.
     *
     * @return array<string, mixed>
     */
    private static function guideHoldings(): array
    {
        $until = CarbonImmutable::now('UTC')->modify('+30 days')->format('Y-m-d');

        return self::page([CertificationPermissionsScreensTest::holding('guideHolding', 'other', 'Sample Person', 'guide', 'Orientation instructor', $until, null)]);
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
