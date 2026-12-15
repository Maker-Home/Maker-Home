<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\PersonSections;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\ItemAnswers as I;

/**
 * The rounds an admin's page of a person reads in (docs/codingStandards.md, Pages: a page that needs
 * several answers asks for them at once, and reads a record once, naming the includes it draws): the read
 * of who is calling first, alone; then the person, with the eleven includes the cards draw, with the
 * organization; then, once the person is given, every read of every section the caller may open that needs
 * only the person, the account with its three includes and the neighbors where the page was opened from the
 * list among them, together; then a membership billed that the person's read does not carry, once the
 * account is given; then the plan of a membership with free months left. Opened with nothing more in its
 * address, the page makes thirteen calls. The page is held for a caller who holds every permission, for one who
 * lacks each section's permissions in turn, whose section's reads are left out of every round, for a person
 * refused, after whom nothing is read, and for an account refused, after which nothing that waits on it is
 * read. Each test names every call the page makes, in order, and each round sent together, so a change that
 * adds a call, or moves one between rounds, fails here. The section's tests hold what each read draws.
 */
final class PersonPageRoundsTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string RUN = 'RunRunRunRunRunRunRun01';

    /** The includes the person is read with, in the order the page names them. */
    private const string INCLUDES = 'agreements,identityChecks,affiliations,messages,recurringItems,signInSessions,personalTokens,certificationHoldings,accessCards,badgeEnrollments,registrations,noShows';

    /** The Details section's read that needs only the person: the note admins keep on them. */
    private const array DETAILS = ['readPersonNote'];

    /** The rounds of the Overview's reads of a person whose record says there is something on every card. */
    private const array OVERVIEW = ['listPersonMemberships', 'readPersonPhoto', 'readPersonPrivatePhoto', 'readCertification', 'listRoles', 'readPersonImportRefresh', 'listPersonRequirements'];

    /** Billing's reads that need only the person: the account with its includes, the cases, and the credit paid out. */
    private const array BILLING = ['readAccount', 'listPersonRecoveryCases', 'listPersonCreditPayoutOrders', 'listAccountingPayees', 'listAccountingPostings', 'listPlugins'];

    /** What waits on the account: the membership billed that the person's read does not carry. */
    private const array BILLING_LISTS = ['readMembership'];

    /** The reads of the Access section when it opens: none, its three cards come with the person. */
    private const array ACCESS = [];

    /** The reads a person makes of their own page by relationship alone, after the person and the organization. */
    private const array RELATIONSHIP_READS = [
        'GET /api/v1/people/'.self::ME.'/account include',
        'GET /api/v1/people/'.self::ME.'/recoveryCases returnTotalSize',
    ];

    /** The reads of the Registrations section when it opens: the blocks, beside the no-shows that come with the person. */
    private const array REGISTRATIONS = ['listRegistrationBlocks'];

    /** The reads of the Violations section when it opens: the person's violations and the two thresholds. */
    private const array VIOLATIONS = ['listPersonViolations', 'readSetting', 'readSetting'];

    /** The reads of the Access section where the address asks for a later page of each card. */
    private const array ACCESS_LATER = ['listAccessCards', 'listBadgeEnrollments'];

    /** The reads of the Registrations section where the address asks for a later page of each card. */
    private const array REGISTRATIONS_LATER = ['listPersonRegistrations', 'listPersonNoShows', 'listRegistrationBlocks'];

    public function test_the_page_reads_the_person_then_every_sections_reads_together_then_what_waits_on_them(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->scriptEverySection();

        $this->get(self::PAGE.'?from='.rawurlencode('/admin/people').'&memberships=all&refreshRun='.self::RUN.'&cursor=pageTwo')->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/organization',
            'GET '.self::PERSON.' include',
            'GET '.self::PERSON.'/note',
            'GET '.self::PERSON.'/memberships returnTotalSize',
            'GET '.self::PERSON.'/photo',
            'GET '.self::PERSON.'/privatePhoto',
            'GET /api/v1/certifications/'.A::id('guide'),
            'GET /api/v1/roles limit',
            'GET '.self::PERSON.'/importRefreshes/'.self::RUN,
            'GET '.self::PERSON.'/requirements',
            'GET '.self::PERSON.'/account include',
            'GET '.self::PERSON.'/recoveryCases returnTotalSize',
            'GET '.self::PERSON.'/creditPayoutOrders returnTotalSize',
            'GET '.self::PERSON.'/accountingPayees',
            'GET /api/v1/accountingPostings limit,personId,state',
            'GET /api/v1/plugins capability,state',
            'GET /api/v1/registrationBlocks personId',
            'GET '.self::PERSON.'/violations limit,returnTotalSize',
            'GET /api/v1/settings/violationSuspendAtPoints',
            'GET /api/v1/settings/violationEndAtPoints',
            'GET '.self::PERSON.'/messages cursor,limit,returnTotalSize',
            'GET '.self::PERSON.'/activity limit,returnTotalSize',
            'GET '.self::PERSON.'/neighbors',
            'GET /api/v1/memberships/'.A::id('membership'),
            'GET /api/v1/plans/'.A::id('plan'),
            'GET /api/v1/permissions limit',
        ], $this->made());
        $this->assertSame([
            ['readOrganization', 'readPerson'],
            [...self::DETAILS, ...self::OVERVIEW, ...self::BILLING, ...self::ACCESS, ...self::REGISTRATIONS, ...self::VIOLATIONS, 'listPersonMessages', 'listPersonActivity', 'readPersonNeighbors'],
            self::BILLING_LISTS,
            ['readPlan'],
        ], $this->api->sentTogether);
        $this->assertSame(self::INCLUDES, $this->api->callsTo('GET', self::PERSON)[0]['query']['include']);
        $this->assertSame('paymentMethods,invoices,payments', $this->api->callsTo('GET', self::PERSON.'/account')[0]['query']['include']);
    }

    public function test_opened_alone_the_page_makes_seventeen_calls(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['profileFields' => [['fieldKey' => 'pronouns', 'name' => 'Pronouns', 'type' => 'text', 'value' => 'they/them']]]));
        $this->api->respond('GET', '/api/v1/profileFields', 200, self::page([]));

        $this->get(self::PAGE)->assertOk();

        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/organization',
            'GET '.self::PERSON.' include',
            'GET /api/v1/profileFields limit',
            'GET '.self::PERSON.'/note',
            'GET '.self::PERSON.'/requirements',
            'GET '.self::PERSON.'/account include',
            'GET '.self::PERSON.'/recoveryCases returnTotalSize',
            'GET '.self::PERSON.'/creditPayoutOrders returnTotalSize',
            'GET '.self::PERSON.'/accountingPayees',
            'GET /api/v1/accountingPostings limit,personId,state',
            'GET /api/v1/plugins capability,state',
            'GET /api/v1/registrationBlocks personId',
            'GET '.self::PERSON.'/violations limit,returnTotalSize',
            'GET /api/v1/settings/violationSuspendAtPoints',
            'GET /api/v1/settings/violationEndAtPoints',
            'GET '.self::PERSON.'/activity limit,returnTotalSize',
        ], $this->made(), 'Who is calling, the organization, the person, the fields, the note, what entering requires, the account, the cases, the credit paid out, the person\'s customer and vendor in the books, whether a posting of theirs waits, the accounting plugin, the blocks, the violations with the two thresholds and the activity.');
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
            'Billing' => [[PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView], self::BILLING, true, ['/account', '/paymentMethods', '/invoices', '/payments', '/recoveryCases', '/creditPayoutOrders']],
            'Access' => [[PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView, PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView], self::ACCESS_LATER, false, ['/certificationHoldings', '/accessCards', '/badgeEnrollments']],
            'Registrations' => [[PermissionKey::EventsRegistrationView, PermissionKey::EventsRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView], self::REGISTRATIONS_LATER, false, ['/registrations', '/noShows']],
            'Violations' => [[PermissionKey::MembersViolationView], self::VIOLATIONS, false, ['/violations']],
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
        $this->get(self::PAGE.'?memberships=all&refreshRun='.self::RUN.'&cursor=pageTwo&types=scan&activityCursor=old&accessCardsCursor=two'
            .'&phonesCursor=two&registrationsCursor=two&noShowsCursor=two&confirmActivity=1')->assertOk();

        foreach ($paths as $path) {
            $this->assertSame([], array_values(array_filter($this->made(), static fn (string $call): bool => str_starts_with($call, 'GET '.self::PERSON.$path.' ') || $call === 'GET '.self::PERSON.$path)), $path.' is not read.');
        }
        if ($notRead === self::REGISTRATIONS_LATER) {
            $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrationBlocks'));
        }
        $all = [...self::OVERVIEW, ...self::BILLING, ...self::ACCESS_LATER, ...self::REGISTRATIONS_LATER, ...self::VIOLATIONS, 'listPersonMessages', 'listPersonActivity'];
        $rounds = [['readOrganization', 'readPerson'], [...self::DETAILS, ...array_values(array_diff($all, $notRead, $messages ? ['readPersonPhoto'] : []))]];
        if (! $billing) {
            $rounds[] = self::BILLING_LISTS;
            $rounds[] = ['readPlan'];
        }
        $this->assertSame($rounds, $this->api->sentTogether);
    }

    public function test_a_caller_who_opens_sections_by_relationship_alone_has_their_reads_made_and_no_other(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->answerOtherSections(self::ME);
        // The server gives a person their own no-shows only by a role's permission, so their read does not offer them.
        $this->api->respond('GET', '/api/v1/people/'.self::ME.'/noShows', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));
        $this->api->respond('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME));

        $html = (string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent();

        $me = '/api/v1/people/'.self::ME;
        $this->assertSame(['GET /api/v1/tokens/current include', 'GET /api/v1/organization', 'GET '.$me.' include', ...self::RELATIONSHIP_READS], $this->made(), 'The person themselves opens what the record is theirs for, and nothing else is read.');
        $this->assertStringNotContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::BILLING), 'Their own billing opens to them by relationship.');
        $this->assertStringContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::ACTIVITY), 'No relationship gives the activity.');
    }

    public function test_the_fields_the_organization_defines_are_read_with_the_other_sections_once_the_person_gives_a_class_of_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonEdit);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['profileFields' => [['fieldKey' => 'pronouns', 'name' => 'Pronouns', 'type' => 'text', 'value' => 'they/them']]]));
        $this->api->respond('GET', '/api/v1/profileFields', 200, self::page([]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk();
        $given = $this->api->sentTogether;
        $this->api->sentTogether = [];
        $this->get(self::PAGE)->assertOk();

        $this->assertSame(['readOrganization', 'readPerson'], $given[0]);
        $this->assertContains('listProfileFields', $given[1], 'The fields are read in the round after the person, with the sections\' reads.');
        $this->assertNotContains('listProfileFields', array_merge(...$this->api->sentTogether), 'A person whose read gives no class of them has none read.');
    }

    public function test_a_person_refused_has_nothing_read_after_the_person(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 404, self::refusal('notFound', 'There is no such person.'));

        $this->get(self::PAGE.'?from='.rawurlencode('/admin/people').'&memberships=all&cursor=pageTwo')->assertNotFound();

        $this->assertSame(['GET /api/v1/tokens/current include', 'GET /api/v1/organization', 'GET '.self::PERSON.' include'], $this->made(), 'Nothing about a person is read before the person is given.');
        $this->assertSame([['readOrganization', 'readPerson']], $this->api->sentTogether);
    }

    public function test_an_account_refused_has_nothing_that_waits_on_it_read_and_the_rest_of_the_page_stands(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON.'/account', 404, self::refusal('notFound', 'There is no such account.'));
        $this->scriptEverySection();

        $html = (string) $this->get(self::PAGE.'?memberships=all&refreshRun='.self::RUN.'&cursor=pageTwo')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/memberships/'.A::id('membership')), 'Nothing that waits on the account is read.');
        $this->assertSame([['readOrganization', 'readPerson'], [...self::DETAILS, ...self::OVERVIEW, ...self::BILLING, ...self::ACCESS, ...self::REGISTRATIONS, ...self::VIOLATIONS, 'listPersonMessages', 'listPersonActivity']], $this->api->sentTogether);
        $this->assertStringNotContainsString('data-testid="recoveryCases"', $html, 'The cases, read beside the account, are not drawn.');
        $this->assertStringContainsString('There is no such account.', $html);
        $this->assertStringContainsString('data-testid="accessCards"', $html, 'The other sections stand.');
    }

    public function test_the_overview_asks_no_later_page_of_sign_ins_where_the_persons_read_does_not_offer_them(): void
    {
        $this->holdingAllBut(PermissionKey::MembersRecurringItemView, PermissionKey::MembersSignInSessionView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org']));
        $this->api->respond('GET', self::PERSON.'/signInSessions', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));
        $this->api->respond('GET', self::PERSON.'/personalTokens', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));

        $this->get(self::PAGE.'?signInsCursor=two&tokensCursor=two')->assertOk();

        $this->assertSame([], [...$this->api->callsTo('GET', self::PERSON.'/signInSessions'), ...$this->api->callsTo('GET', self::PERSON.'/personalTokens'), ...$this->api->callsTo('GET', self::PERSON.'/recurringItems')]);
        $this->assertSame([...self::DETAILS, 'listPersonRequirements', 'readAccount'], array_slice($this->api->sentTogether[1], 0, 3), 'No private photo is on record, so none is read.');
    }

    public function test_the_access_section_leaves_out_the_card_the_persons_read_does_not_offer(): void
    {
        $this->holdingAllBut(PermissionKey::AccessAccessCardView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON.'/accessCards', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE.'?accessCardsCursor=two')->assertOk()->getContent();

        $this->assertNotContains('listAccessCards', array_merge(...$this->api->sentTogether), 'No later page is asked of a list the read does not offer.');
        $this->assertStringNotContainsString('data-testid="accessCards"', $html);
        $this->assertStringContainsString('data-testid="badge"', $html);
    }

    public function test_the_registrations_section_asks_no_blocks_where_the_persons_read_does_not_offer_the_no_shows(): void
    {
        $this->holdingAllBut(PermissionKey::EventsRegistrationBlockView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON.'/noShows', 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSame([], array_intersect(['listPersonNoShows', 'listRegistrationBlocks'], array_merge(...$this->api->sentTogether)));
        $this->assertStringContainsString('data-testid="registrations"', $html);
        $this->assertStringNotContainsString('data-testid="personNoShows"', $html);
    }

    public function test_the_messages_section_asks_no_later_page_where_the_person_came_without_the_first(): void
    {
        $this->holdingAllBut(PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $this->get(self::PAGE.'?cursor=pageTwo')->assertOk();

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/messages'));
    }

    public function test_the_activity_section_reads_nothing_for_a_caller_who_may_not_read_the_activity(): void
    {
        $this->holdingAllBut(PermissionKey::MembersActivityView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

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
        $this->api->respond('GET', self::PERSON, 200, array_diff_key(self::person(self::OTHER, [
            'etag' => '"r48056cc0ae104abc675a590c6250ffcd"',
            'photoUrl' => ContractAnswers::PHOTO_URL, 'privatePhoto' => ['url' => 'https://server.example.org/api/v1/people/Ph0to0000000000000000001/privatePhoto?v=0123456789abcdef', 'takenAt' => self::at('-3 days'), 'takenBy' => null], 'secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org',
            'roles' => [A::roleGrant('membershipRole', 'other', 'Sample Person', 'membership', 'Membership')], 'memberships' => [],
            'included' => ['certificationHoldings' => self::guideHoldings(), 'messages' => self::page([])],
            'includable' => ['agreements', 'identityChecks', 'certificationHoldings', 'messages'], 'includeWaiting' => [],
        ]), array_flip($without)));
        $this->api->respond('GET', self::PERSON.'/neighbors', 200, ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->respond('GET', self::PERSON.'/memberships', 200, self::page([]));
        $this->api->respondWithFile('GET', self::PERSON.'/photo', 'photo', 'image/png', 'photo.png');
        $this->api->respondWithFile('GET', self::PERSON.'/privatePhoto', 'private', 'image/png', 'privatePhoto.png');
        $this->api->respond('GET', self::PERSON.'/signInSessions', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/roles', 200, self::page([A::role('membership', 'Membership', ['members.person.view'])]));
        $this->api->respond('GET', '/api/v1/certifications/'.A::id('guide'), 404, self::refusal('notFound', 'There is no such certification.'));
        $this->api->respond('GET', self::PERSON.'/importRefreshes/'.self::RUN, 404, self::refusal('notFound', 'That was not found.'));
        $this->api->respond('GET', self::PERSON.'/account', 200, [...M::account(), 'personId' => self::OTHER, 'etag' => '"r30f2ddd827003157df4dfcd5bbb8b349"', 'things' => [B::billedThing()]]);
        $this->api->respond('GET', '/api/v1/memberships/'.A::id('membership'), 200, ['freeMonthsLeft' => 2] + B::membership());
        $this->api->respond('GET', '/api/v1/plans/'.A::id('plan'), 200, I::plan('plan', 'Sample Plan'));
        $this->api->respond('GET', self::PERSON.'/messages', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/permissions', 200, self::page(A::catalogue()));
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
