<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonAccessReader;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\InPlace;

/**
 * The Access section of a person's page as an admin reads it (docs/design.md ADM-2, ACC-4, ACC-6, ACC-13,
 * ACC-18, CERT-6, CERT-9, R582), and the links of the page's head to its sections: each section drawn for
 * every admin, its heading with the kit's words in place of its cards where the caller may not open it.
 * The section holds the Certifications card, the Access cards card and the Badge card, each read only
 * where the caller may see it, and the way to the person's scans. Unassign and Revoke act in place on
 * their row.
 */
final class PersonAccessSectionTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** Where an act of the section leads back to: the page, at the section. */
    private const string ACCESS = '/admin/people/'.self::OTHER.'#'.PersonSections::ACCESS;

    private const string CARD = 'CardCardCardCardCard01';

    private const string PHONE = 'PhonePhonePhonePhone01';

    public function test_the_head_links_every_section_for_an_admin_with_every_permission_and_flags_billing_overdue(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['balance' => self::balance(2500)]));
        $this->answerOtherSections(self::OTHER);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="sectionLinks">.*href="\#overview"[^>]*>Overview.*href="\#billing"[^>]*>Billing <span[^>]*data-testid="sectionFlag"[^>]*>Overdue</span>.*href="\#access"[^>]*>Access.*href="\#registrations"[^>]*>Events.*href="\#messages"[^>]*>Messages.*href="\#details"[^>]*>Details.*href="\#account"[^>]*>Account.*href="\#activity"[^>]*>Activity#s', $html);
        $this->assertStringNotContainsString('data-testid="noPermission"', $html);
        $this->assertStringNotContainsString('data-testid="tabStrip"', $html);
        $this->assertStringNotContainsString('id="tabStrip"', $html, 'No tab control stands on the page but the head\'s own row.');
    }

    public function test_the_summary_of_the_at_a_glance_column_sums_up_the_tabs_each_line_a_link_to_its_tab(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['status' => 'good', 'plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"ra7793ccd8b15242824471acee7188626"', 'name' => 'Sample plan'], 'balance' => self::balance(2500), 'emailConfirmed' => false]));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob'), self::accessCard('CardCardCardCardCard02', 'Old fob', ['unassignedAt' => self::at('-9 days')])]));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, self::page([self::phone(self::PHONE, 'Pixel')]));
        $this->answerOtherSections(self::OTHER);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $summary = InPlace::part($html, 'personSummary');

        $this->assertMatchesRegularExpression('#<aside class="mh-record-aside" aria-label="At a glance" data-testid="recordAside">\s*<div class="mh-record-aside__lead" data-testid="recordAsideLead">.*data-testid="glanceContact".*data-testid="summary"#s', $html, 'The contact card and the Summary lead the column.');
        $this->assertStringContainsString('data-testid="glanceEmailNotConfirmed">Email not confirmed', $html);
        $this->assertStringContainsString('data-testid="glancePhone"', $html);
        $this->assertStringContainsString('/adminMessages/new" data-mh-modal data-mh-target="messagesList" data-testid="glanceMessage"', $html, 'The contact card\'s head holds Message, opening the same form as the Messages card.');
        $this->assertStringContainsString('data-testid="glancePhotoNone"', $html, 'A person with no photo shows the kit\'s mark.');
        $this->assertSame(['Status', 'Plan', 'Paid through', 'Owed now', 'Overdue', 'Credit', 'Next charge', 'Access cards', 'Certifications', 'Badge'], array_values(array_intersect(['Status', 'Plan', 'Paid through', 'Owed now', 'Overdue', 'Credit', 'Next charge', 'Agreements', 'Access cards', 'Certifications', 'Badge'], self::terms($summary))), 'Each line the reads gave, in order; the agreements, which the read did not give, are left out.');
        $this->assertStringContainsString('data-testid="summaryCertifications"><a href="#access">None</a></dd>', $summary);
        $this->assertStringContainsString('data-testid="summaryPlan">Sample plan</dd>', $summary);
        $this->assertStringContainsString('data-testid="summaryAccessCards"><a href="#access">1 current</a></dd>', $summary);
        $this->assertStringContainsString('data-testid="summaryBadge"><a href="#access">1 phone</a></dd>', $summary);
        $this->assertMatchesRegularExpression('#data-testid="owed"><a href="\#billing">\$[0-9.]+</a></dd>#', $summary);
        $this->assertStringContainsString('data-testid="toAccount"', $summary, 'The button to their account stands at its foot.');
    }

    public function test_the_summary_sums_up_the_id_check_the_affiliations_the_roles_and_the_guardians_each_a_link_to_its_tab(): void
    {
        $this->holding(...PermissionKey::cases());
        $affiliation = static fn (bool $holds): array => [
            'id' => $holds ? 'AffilHoldsHoldsHolds01' : 'AffilEndedEndedEnded01', 'etag' => self::PERSON_TAG, 'personId' => self::OTHER,
            'affiliationType' => ['id' => 'TypeStudentStudentSt01', 'etag' => self::PERSON_TAG, 'name' => 'Student'],
            'expiresOn' => '2099-06-14', 'holds' => $holds, 'recordedAt' => self::at('-3 days'), 'endedAt' => $holds ? null : self::at('-1 day'),
            'recordedBy' => null, 'recordedByIntegrationKey' => null, 'endedBy' => null, 'endedByIntegrationKey' => null, 'endReason' => $holds ? null : 'Left the school',
        ];
        $check = ['id' => 'CheckCheckCheckCheck01', 'etag' => self::PERSON_TAG, 'personId' => self::OTHER, 'documentType' => 'passport', 'checkedBy' => null, 'checkedAt' => '2026-03-14T15:00:00Z'];
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'roles' => [A::roleGrant('membershipRole', 'other', 'Sample Person', 'membership', 'Membership')],
            'guardians' => [['id' => self::THIRD, 'etag' => self::PERSON_TAG, 'name' => 'Sample Guardian', 'email' => null, 'phone' => null], ['id' => self::ME, 'etag' => self::PERSON_TAG, 'name' => 'Other Guardian', 'email' => null, 'phone' => null]],
            'included' => ['identityChecks' => self::page([$check]), 'affiliations' => self::page([$affiliation(true), $affiliation(false)])],
            'includable' => ['identityChecks', 'affiliations'], 'includeWaiting' => [],
        ]));
        $this->api->respond('GET', '/api/v1/roles', 200, self::page([A::role('membership', 'Membership', ['members.person.view'])]));
        $this->api->respond('GET', '/api/v1/permissions', 200, self::page(A::catalogue()));
        $this->answerOtherSections(self::OTHER);

        $summary = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personSummary');

        $this->assertSame(['Badge', 'ID check', 'Affiliations', 'Roles', 'Guardians'], array_slice(self::terms($summary), -5), 'The four lines follow Badge, in this order.');
        $this->assertMatchesRegularExpression('#data-testid="summaryIdentityCheck">\s*<a href="\#overview"><time[^>]*>14 Mar 2026</time>\s*</a>\s*</dd>#', $summary);
        $this->assertStringContainsString('data-testid="summaryAffiliations"><a href="#overview">1 current</a></dd>', $summary, 'An affiliation ended is not counted.');
        $this->assertStringContainsString('data-testid="summaryRoles"><a href="#account">1 role</a></dd>', $summary);
        $this->assertStringContainsString('data-testid="summaryGuardians"><a href="#overview">2 guardians</a></dd>', $summary);
        $this->assertStringContainsString('personSummary', ShowPerson::GUARDIANS, 'A guardian added or removed redraws the Summary.');
        $this->assertStringContainsString('personSummary', ShowPerson::IDENTITY, 'A save of Check ID redraws the Summary.');
        $this->assertStringContainsString('personSummary', ShowPerson::AFFILIATIONS, 'An affiliation recorded or ended redraws the Summary.');
    }

    /**
     * The terms of a description list, in order.
     *
     * @return list<string>
     */
    private static function terms(string $html): array
    {
        preg_match_all('#<dt>([^<]+)</dt>#', $html, $found);

        return $found[1];
    }

    public function test_each_section_the_caller_may_not_open_stands_with_its_heading_and_the_kits_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $person = self::person(self::OTHER);
        unset($person['contactPoints']);
        $this->api->respond('GET', self::PERSON, 200, $person);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#href="\#overview"[^>]*>Overview.*href="\#billing"[^>]*>Billing.*href="\#access"[^>]*>Access.*href="\#messages"[^>]*>Messages#s', $html, 'Every section keeps its link.');
        foreach ([PersonSections::BILLING => 'Billing', PersonSections::ACCESS => 'Access', PersonSections::REGISTRATIONS => 'Events', PersonSections::MESSAGES => 'Messages', PersonSections::ACTIVITY => 'Activity'] as $id => $title) {
            $section = PersonPageAnswers::section($html, $id);
            $this->assertStringContainsString('>'.$title.'</h2>', $section, $title.' keeps its heading.');
            $this->assertStringContainsString('data-testid="noPermission"', $section, $title.' says the caller may not open it.');
            $this->assertStringContainsString(NoPermission::WORDS, $section);
        }
        $this->assertStringNotContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::OVERVIEW));
        $this->assertStringNotContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::ACCOUNT), 'Account is open to every caller who reads the person.');
        $summary = InPlace::part($html, 'personSummary');
        foreach (['data-testid="owed"', 'data-testid="overdue"', 'data-testid="nextCharge"', 'data-testid="toAccount"'] as $money) {
            $this->assertStringNotContainsString($money, $summary, 'A closed Billing leaves the money lines out of the Summary.');
        }
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', self::PERSON], array_column($this->api->calls, 'path'), 'No section the caller may not open is read.');
    }

    public function test_any_one_of_its_permissions_opens_the_access_section(): void
    {
        $this->answerOtherSections(self::OTHER);
        foreach ([PermissionKey::CertificationsCertificationHoldingView, PermissionKey::AccessAccessCardView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView] as $permission) {
            $this->holding(PermissionKey::MembersPersonView, $permission);
            $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

            $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

            $this->assertStringNotContainsString('data-testid="noPermission"', PersonPageAnswers::section($html, PersonSections::ACCESS), $permission->value.' opens the section.');
        }
    }

    public function test_the_access_section_reads_its_three_cards_and_draws_them_with_the_way_to_the_scans(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::CertificationsCertificationHoldingCreate, PermissionKey::CertificationsCertificationHoldingRevoke,
            PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardDelete, PermissionKey::AccessAccessCardMineDelete, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView, PermissionKey::AccessBadgeEnrollmentDelete, PermissionKey::AccessBadgeEnrollmentMineDelete, PermissionKey::AccessAccessRecordView, PermissionKey::AccessToolSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->scriptCards(
            [self::certificationHolding('HoldingHoldingHolding1', 'Laser engraver', 'current')],
            [self::accessCard(self::CARD, 'Blue fob', ['assignedBy' => ['id' => self::THIRD, 'etag' => '"r26c159807ca8e23a63d13e89470fd545"', 'name' => 'Door Admin']]), self::accessCard('CardCardCardCardCard02', 'Old card', ['unassignedAt' => self::at('-2 days')])],
            [self::phone(self::PHONE, 'Pixel', ['lastUsedAt' => self::at('-1 hour')]), self::phone('PhonePhonePhonePhone02', 'Old phone', ['revokedAt' => self::at('-3 days')])],
        );

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();

        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', self::PERSON],
            array_column($this->api->calls, 'path'), 'The three cards come with the person, and no entry of the access record is read.');
        $this->assertStringContainsString('certificationHoldings,accessCards,badgeEnrollments', $this->api->callsTo('GET', self::PERSON)[0]['query']['include']);
        $page->assertSeeInOrder(['data-testid="certifications"', 'Laser engraver', 'data-testid="accessCards"', 'Access cards', 'Name', 'Assigned', 'Assigned by', 'Status',
            'Blue fob', 'Door Admin', 'Current', 'Unassign', 'Old card', 'Unassigned', 'data-testid="badge"', 'Badge', 'Phone', 'Enrolled', 'Last used', 'Status',
            'Pixel', 'Working', 'Revoke', 'Old phone', 'Never', 'Revoked', 'data-testid="scans"', 'Scans at doors and machines'], false);
        $page->assertSee('href="http://localhost/admin/people/'.self::THIRD.'">Door Admin</a>', false);
        $page->assertSee('Unassign Blue fob?')->assertSee('It stops opening doors and machines now.');
        $page->assertSee('action="http://localhost'.self::PAGE.'/accessCards/'.self::CARD.'/removal"', false);
        $page->assertSee('Revoke the badge on Pixel?')->assertSee('The badge stops working on that phone now.');
        $page->assertSee('action="http://localhost'.self::PAGE.'/badgeEnrollments/'.self::PHONE.'/revocation"', false);
        $page->assertSee('href="http://localhost/admin/accessRecords?personId='.self::OTHER.'&amp;action=start" data-testid="scansLink"', false);
        $this->assertSame(1, substr_count($html, 'data-testid="unassignAccessCard"'), 'A card unassigned already is offered no Unassign.');
        $this->assertSame(1, substr_count($html, 'data-testid="revokeBadge"'), 'A phone revoked already is offered no Revoke.');
        $this->assertStringNotContainsString('Unassign Old card?', $html);
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_empty_cards_say_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, self::page([]));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSee('No access cards.')->assertSee('No phones enrolled.');
    }

    public function test_each_card_is_left_out_without_its_permission_and_the_scans_link_is_drawn_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, self::page([]));

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['certifications', 'accessCards'] as $card) {
            $page->assertDontSee('data-testid="'.$card.'"', false);
        }
        $page->assertSee('data-testid="badge"', false);
        self::assertControlDisabled($page, 'scansLink');
        $page->assertDontSee('/admin/accessRecords', false);
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', self::PERSON], array_column($this->api->calls, 'path'));
    }

    public function test_cancel_on_grant_and_on_revoke_leads_to_the_access_section(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::CertificationsCertificationView, PermissionKey::CertificationsCertificationHoldingCreate, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::CertificationsCertificationHoldingRevoke);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/certifications', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/certificationHoldings/HoldingHoldingHolding1', 200, self::certificationHolding('HoldingHoldingHolding1', 'Laser engraver', 'current'));

        $grant = (string) $this->get(self::PAGE.'/certifications/new')->assertOk()->getContent();
        $revoke = (string) $this->get('/admin/certificationHoldings/HoldingHoldingHolding1/revoke')->assertOk()->getContent();

        foreach ([$grant, $revoke] as $form) {
            $this->assertMatchesRegularExpression('~<a[^>]*href="http://localhost'.self::ACCESS.'"[^>]*>Cancel</a>~', $form);
            $this->assertStringNotContainsString('href="http://localhost'.self::PAGE.'"', $form);
        }
    }

    public function test_the_access_section_draws_every_act_disabled_for_an_admin_who_may_only_see_the_cards(): void
    {
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::AccessAccessCardView, PermissionKey::AccessBadgeEnrollmentView], function (): void {
            $this->answerOtherSections(self::OTHER);
            $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
            $this->scriptCards([self::certificationHolding('HoldingHoldingHolding1', 'Laser engraver', 'current')], [self::accessCard(self::CARD, 'Blue fob')], [self::phone(self::PHONE, 'Pixel')]);
        }, ['giveItem', 'recordPaper', 'toAccount', 'changesToPerson', 'changesByPerson', 'recordViolation', 'discard', 'discardItem']);
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->scriptCards([self::certificationHolding('HoldingHoldingHolding1', 'Laser engraver', 'current')], [self::accessCard(self::CARD, 'Blue fob')], [self::phone(self::PHONE, 'Pixel')]);

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['grantCertification', 'revokeCertification', 'unassignAccessCard', 'revokeBadge', 'scansLink'] as $control) {
            self::assertControlDisabled($page, $control);
        }
        $page->assertDontSee('/removal"', false)->assertDontSee('/revocation"', false)->assertDontSee('/revoke"', false);
    }

    public function test_unassign_is_sent_and_redraws_the_access_cards_in_place_and_a_refusal_is_drawn_on_the_row(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessAccessCardDelete, PermissionKey::AccessAccessCardMineDelete);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('DELETE', self::PERSON.'/accessCards/'.self::CARD, 200, self::accessCard(self::CARD, 'Blue fob', ['unassignedAt' => self::at('-1 minute')]));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob', ['unassignedAt' => self::at('-1 minute')])]));
        $this->api->respond('DELETE', self::PERSON.'/accessCards/'.self::CARD, 404, self::refusal('notFound', 'That was not found.'));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob')]));

        $this->call('POST', self::PAGE.'/accessCards/'.self::CARD.'/removal', [], [], [], InPlace::pressed(PersonAccessReader::CARDS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::ACCESS);
        $unassigned = (string) $this->get(self::PAGE, InPlace::read(PersonAccessReader::CARDS))->assertOk()->getContent();
        $this->call('POST', self::PAGE.'/accessCards/'.self::CARD.'/removal', [], [], [], InPlace::pressed(PersonAccessReader::CARDS, 'http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::ACCESS);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(PersonAccessReader::CARDS))->assertOk()->getContent(), 'personAccessCards');

        $card = InPlace::part($unassigned, 'personAccessCards');
        $this->assertStringContainsString('Unassigned', $card);
        $this->assertStringNotContainsString('data-testid="unassignAccessCard"', $card, 'An unassigned card is offered no Unassign.');
        $this->assertStringNotContainsString('data-testid="done"', $unassigned);
        $this->assertMatchesRegularExpression('#data-testid="accessCard".*data-testid="unassignAccessCard".*That was not found\.#s', $refused, 'The refusal is drawn on the card\'s row.');
        $this->assertCount(2, $this->api->callsTo('DELETE', self::PERSON.'/accessCards/'.self::CARD));
    }

    public function test_revoke_is_sent_and_redraws_the_badge_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView, PermissionKey::AccessBadgeEnrollmentDelete, PermissionKey::AccessBadgeEnrollmentMineDelete);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('DELETE', self::PERSON.'/badgeEnrollments/'.self::PHONE, 200, self::phone(self::PHONE, 'Pixel', ['revokedAt' => self::at('-1 minute')]));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, self::page([self::phone(self::PHONE, 'Pixel', ['revokedAt' => self::at('-1 minute')])]));

        $this->call('POST', self::PAGE.'/badgeEnrollments/'.self::PHONE.'/revocation', [], [], [], InPlace::pressed(PersonAccessReader::BADGE, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::ACCESS);
        $html = (string) $this->get(self::PAGE, InPlace::read(PersonAccessReader::BADGE))->assertOk()->getContent();

        $badge = InPlace::part($html, 'personBadge');
        $this->assertStringContainsString('Revoked', $badge);
        $this->assertStringNotContainsString('data-testid="revokeBadge"', $badge, 'A revoked phone is offered no Revoke.');
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('DELETE', self::PERSON.'/badgeEnrollments/'.self::PHONE));
    }

    public function test_a_card_the_persons_read_could_not_give_says_so_in_its_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/certificationHoldings', 503, self::refusal('unavailable', 'The certifications cannot be read now.'));
        $this->api->respond('GET', self::PERSON.'/accessCards', 503, self::refusal('unavailable', 'The access cards cannot be read now.'));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 503, self::refusal('unavailable', 'The phones cannot be read now.'));

        $page = $this->get(self::PAGE)->assertOk();

        $failed = IncludeStatus::Failed->sentence();
        $page->assertSeeInOrder(['data-testid="certifications"', $failed, 'data-testid="accessCards"', $failed, 'data-testid="badge"', $failed], false);
        self::assertControlDisabled($page, 'grantCertification');
    }

    public function test_each_card_says_the_total_its_include_counts(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, ['totalSize' => 42, 'totalSizeIsMore' => false] + self::page([self::accessCard(self::CARD, 'Blue fob')], 'cardsTwo'));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, ['totalSize' => 7, 'totalSizeIsMore' => false] + self::page([self::phone(self::PHONE, 'Pixel')]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['data-testid="accessCards"', '42 total', 'data-testid="badge"', '7 total'], false);
    }

    public function test_a_later_page_of_the_cards_keeps_the_phones_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView, PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, self::page([self::accessCard(self::CARD, 'Blue fob')], 'cardsThree'));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, self::page([self::phone(self::PHONE, 'Pixel')]));

        $page = $this->get(self::PAGE.'?accessCardsCursor=cardsTwo&phonesCursor=phonesTwo')->assertOk();

        $this->assertSame(['cursor' => 'cardsTwo', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PERSON.'/accessCards')[0]['query']);
        $this->assertSame(['cursor' => 'phonesTwo', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PERSON.'/badgeEnrollments')[0]['query']);
        $page->assertSee('href="http://localhost'.self::PAGE.'?phonesCursor=phonesTwo&amp;accessCardsCursor=cardsThree" rel="next" data-testid="nextPage" data-mh-target="'.ShowPerson::PAGED.'"', false);
    }

    public function test_the_page_of_a_person_the_caller_may_not_see_is_the_apis_refusal_and_reads_no_card(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->always('GET', self::PERSON, 404, self::refusal('notFound', 'That was not found.'));

        $this->get(self::PAGE)->assertNotFound()->assertSee('That was not found.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/accessCards'));
    }

    public function test_the_certifications_card_is_a_table_of_a_row_a_holding_each_name_leading_to_its_certification(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView, PermissionKey::CertificationsCertificationHoldingCreate, PermissionKey::CertificationsCertificationHoldingRevoke);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $past = self::certificationHolding('HoldingHoldingHolding3', 'Wood lathe', 'expired', refresher: ['program' => ['id' => 'ProgramProgramProgramCou2', 'etag' => '"re0d3b71d1cb9427beee364d9ff411d06"', 'name' => 'Lathe refresher'], 'nextSession' => ['id' => 'EventEventEventEvent01', 'etag' => '"re0d3b71d1cb9427beee364d9ff411d07"', 'title' => 'Lathe refresher', 'startsAt' => self::at('+9 days')]]);
        $past['lastGrant']['unmetRequirements'] = [
            ['type' => 'agreement', 'document' => ['id' => 'DocumentDocumentDocum1', 'etag' => '"r2c4e6a8b0d1f3e5a7c9b1d3f5e7a9c0b"', 'title' => 'Shop rules'], 'accepts' => null],
        ];
        $past['lastGrant']['note'] = 'Checked <the> fence and the push stick.';
        $this->api->respond('GET', self::PERSON.'/certificationHoldings', 200, self::page([
            self::certificationHolding('HoldingHoldingHolding1', 'Laser engraver', 'dueForRenewal', refresher: ['program' => ['id' => 'ProgramProgramProgramCou1', 'etag' => '"re0d3b71d1cb9427beee364d9ff411d06"', 'name' => 'Laser refresher'], 'nextSession' => null]),
            self::certificationHolding('HoldingHoldingHolding2', 'Track saw', 'revoked', revocation: ['revokedAt' => self::at('-1 day'), 'revokedBy' => null, 'reason' => 'Ran it <i>without</i> the guard.']),
            $past,
        ]));

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeInOrder(['data-testid="certifications"', 'Grant', '<table', 'Certification', 'Status', 'Valid until', 'Granted', 'Note',
            'Laser engraver', 'Due for renewal', 'Refresher due: Laser refresher, no class scheduled', 'Granted by hand', 'Revoke',
            'Track saw', 'Revoked', 'Reason: Ran it &lt;i&gt;without&lt;/i&gt; the guard.', 'data-testid="personCertificationUntil"', '<time datetime=',
            'Wood lathe', 'Expired', 'Refresher due: Lathe refresher, next class <time', 'title="Checked <the> fence and the push stick. Granted without: Shop rules signed">Checked &lt;the&gt; fence and the push stick. Granted without: Sh…</span>'], false);
        $this->assertSame(3, substr_count($html, 'data-testid="personCertification"'), 'One row a holding.');
        foreach (['1', '2', '3'] as $n) {
            $page->assertSee('href="http://localhost/admin/certifications/CertingHoldingHolding'.$n.'" data-testid="personCertificationName"', false);
        }
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/certifications/new" data-mh-modal data-mh-target="personCertifications personSummary personGettingStarted" data-testid="grantCertification"', false);
        $page->assertSee('href="http://localhost/admin/certificationHoldings/HoldingHoldingHolding1/revoke" data-mh-modal', false);
        $this->assertSame(2, substr_count($html, 'data-testid="revokeCertification"'), 'A holding revoked already is offered no Revoke.');
    }

    /**
     * Script the three cards' reads.
     *
     * @param  list<array<string, mixed>>  $holdings  The certifications held.
     * @param  list<array<string, mixed>>  $cards  The access cards.
     * @param  list<array<string, mixed>>  $phones  The phones enrolled.
     */
    private function scriptCards(array $holdings, array $cards, array $phones): void
    {
        $this->api->respond('GET', self::PERSON.'/certificationHoldings', 200, self::page($holdings));
        $this->api->respond('GET', self::PERSON.'/accessCards', 200, self::page($cards));
        $this->api->respond('GET', self::PERSON.'/badgeEnrollments', 200, self::page($phones));
    }

    /**
     * A balance as the person's read carries it, with an amount past its due day.
     *
     * @param  int  $overdue  The amount overdue, in cents.
     * @return array<string, mixed>
     */
    private static function balance(int $overdue): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return ['owed' => $money($overdue), 'overdue' => $money($overdue), 'inCredit' => $money(0), 'awaitingDecision' => $money(0)];
    }

    /**
     * An access card as the API answers it, assigned a month ago by nobody named and current.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function accessCard(string $id, string $name, array $fields = []): array
    {
        return ['id' => $id, 'etag' => '"rf65120fc8d9456baf48c4f84b0aa2b4f"', 'personId' => self::OTHER, 'name' => $name, 'assignedAt' => self::at('-30 days'), 'unassignedAt' => null, 'assignedBy' => null, ...$fields];
    }

    /**
     * A phone enrolled for the badge as the API answers it, enrolled a week ago, never used and working.
     *
     * @param  string  $id  Its enrollment's id.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function phone(string $id, string $name, array $fields = []): array
    {
        return ['id' => $id, 'etag' => '"rf65120fc8d9456baf48c4f84b0aa2b4f"', 'name' => $name, 'createdAt' => self::at('-7 days'), 'lastUsedAt' => null, 'revokedAt' => null, ...$fields];
    }

    /**
     * A holding of the person's as the API answers it, granted by hand by nobody named a year ago.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  The certification's name.
     * @param  string  $state  Where it stands.
     * @param  ?array<string, mixed>  $revocation  Its revocation; null for none.
     * @param  ?array<string, mixed>  $refresher  Its refresher; null for none.
     * @return array<string, mixed>
     */
    private static function certificationHolding(string $id, string $name, string $state, ?array $revocation = null, ?array $refresher = null): array
    {
        return [
            'id' => $id,
            'etag' => '"rf65120fc8d9456baf48c4f84b0aa2b4f"', 'person' => ['id' => self::OTHER, 'etag' => '"r3e612094ce338f1d7a59f3db8b6a7924"', 'name' => 'Sample Person'], 'certification' => ['id' => 'Cert'.substr($id, 4), 'etag' => '"rfb3090567b87ead8306685b4becd4fe4"', 'name' => $name],
            'state' => $state, 'validFrom' => self::on('-1 year'), 'validUntil' => self::on('+20 days'), 'renewableFrom' => self::on('-40 days'), 'renewableUntil' => self::on('+110 days'),
            'documents' => [], 'area' => null, 'lastGrant' => ['id' => 'Grant'.substr($id, 5), 'etag' => '"ra58c2c75c3f966b387303004f46817f5"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => self::at('-1 year'), 'periodStartsOn' => self::on('-1 year'), 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => $refresher, 'revocation' => $revocation, 'neededBy' => [], 'createdAt' => self::at('-1 year'), 'updatedAt' => self::at('-1 day'),
        ];
    }
}
