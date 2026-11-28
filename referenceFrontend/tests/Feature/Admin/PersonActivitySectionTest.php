<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonActivityReader;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\PersonPageAnswers;

/**
 * The Activity section of a person's page as an admin reads it (docs/design.md ADM-2, SEC-8, AUD-7): one
 * list in time order of what the person did and what happened to them, fifty lines at a time, each line
 * its moment, its sentence and, where the admin may open it, a link to its record; the types the server
 * offered as links that narrow the list, keeping the page's other lists; the scans' wait for the caller
 * to confirm it is them, with Confirm it's you, which asks the one dialog only when pressed; and under it
 * the History card. The section says the caller may not open it where they may read neither the activity
 * nor the trail.
 */
final class PersonActivitySectionTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string ACTIVITY = self::PERSON.'/activity';

    private const string PAGE = '/admin/people/'.self::OTHER;

    public function test_the_section_is_the_last_of_the_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="sectionLinks"', '>Messages<', 'href="#activity"', '>Activity', '</nav>', 'data-testid="sectionMessages"', 'data-testid="sectionActivity"', 'data-testid="activity"'], false);
    }

    public function test_an_admin_who_may_read_neither_is_told_so_in_the_section_and_nothing_of_it_is_read(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $section = PersonPageAnswers::section((string) $this->get(self::PAGE)->assertOk()->getContent(), PersonSections::ACTIVITY);

        $this->assertStringContainsString('data-testid="noPermission">', $section);
        $this->assertStringContainsString(NoPermission::WORDS, $section);
        $this->assertStringNotContainsString('data-testid="history"', $section);
        $this->assertSame([], $this->api->callsTo('GET', self::ACTIVITY), 'Nothing of the section is read.');
    }

    public function test_an_admin_who_may_read_the_trail_but_not_activity_opens_the_section_to_the_history_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::SystemAuditEntryView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['data-testid="sectionActivity"', 'data-testid="activityNoPermission"', NoPermission::WORDS, 'data-testid="history"',
            'href="http://localhost/admin/audit?aboutPersonId='.self::OTHER.'" data-testid="changesToPerson"'], false);
        $page->assertDontSee('data-testid="activity"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::ACTIVITY), 'The activity is not read.');
    }

    public function test_each_value_is_drawn_in_its_sentence_under_its_moment(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([
            self::line('scan', 'allowed', ['credentialType' => 'badge', 'toolId' => 'ToolToolToolToolTool01', 'tool' => 'Laser cutter']),
            self::line('scan', 'allowed', ['credentialType' => 'badge', 'areaId' => 'AreaAreaAreaAreaArea01', 'area' => 'Wood shop'], 'Wood shop'),
            self::line('scan', 'refused', ['credentialType' => 'badge', 'reason' => 'membershipLapsed', 'tool' => 'Lathe']),
            self::line('scan', 'refused', ['reason' => 'credentialUnknown']),
            self::line('scan', 'sessionEnded', ['credentialType' => 'badge', 'toolId' => 'ToolToolToolToolTool01', 'tool' => 'Laser cutter', 'seconds' => '4320']),
            self::line('message', 'sent', ['notificationKey' => 'events.reminder', 'channel' => 'email', 'status' => 'delivered']),
            self::line('message', 'sent', ['channel' => 'text', 'status' => 'failed', 'test' => 'true']),
            self::line('invoice', 'raised', ['reference' => 'INV-1001', 'invoiceType' => 'membership', 'total' => '5000', 'currency' => 'USD']),
            self::line('payment', 'received', ['reference' => 'PAY-2001', 'amount' => '2500', 'currency' => 'USD', 'method' => 'cash', 'receivedOn' => self::on('-1 day')]),
            self::line('payment', 'refunded', ['amount' => '1000', 'currency' => 'USD', 'paymentId' => 'PaymentPaymentPayment1', 'paymentReference' => 'PAY-2001']),
            self::line('membership', 'started', ['membershipId' => 'MembershipMembership01', 'planId' => 'PlanPlanPlanPlanPlan01', 'plan' => 'Standard']),
            self::line('membership', 'planChanged', ['plan' => 'Family', 'fromPlan' => 'Standard', 'toPlan' => 'Family']),
            self::line('membership', 'canceled', ['plan' => 'Family']),
            self::line('membership', 'ended', ['plan' => 'Family']),
            self::line('membership', 'lapsed', ['plan' => 'Standard']),
            self::line('membership', 'suspended', []),
            self::line('membership', 'reinstated', []),
            self::line('agreement', 'signed', ['agreement' => 'Shop release', 'version' => '3', 'signer' => 'person', 'place' => 'online']),
            self::line('agreement', 'signed', ['agreement' => 'Shop release', 'version' => '2', 'signer' => 'guardian', 'place' => 'paper', 'voided' => 'true']),
            self::line('change', 'created', ['fields' => 'displayName,legalName,createdAt,updatedAt', 'byPersonId' => 'ByByByByByByByByByBy01', 'by' => 'Sample Admin']),
            self::line('change', 'changed', ['fields' => 'postalLine1,postalCity,emergencyContactName,updatedAt', 'byPersonId' => 'ByByByByByByByByByBy01', 'by' => 'Sample Admin']),
            self::line('change', 'changed', ['fields' => 'displayName,updatedAt'], null, 'KeyKeyKeyKeyKeyKeyKey1'),
            self::line('change', 'changed', ['fields' => 'updatedAt', 'byPersonId' => 'ByByByByByByByByByBy01', 'by' => 'Sample Admin']),
            self::line('change', 'merged', ['fields' => 'mergedIntoPersonId', 'byPersonId' => 'ByByByByByByByByByBy02']),
            self::line('certification', 'granted', ['certificationId' => 'CertCertCertCertCert01', 'certification' => 'Laser cutter', 'method' => 'checkout']),
            self::line('certification', 'renewed', ['certificationId' => 'CertCertCertCertCert01', 'certification' => 'Laser cutter']),
            self::line('certification', 'revoked', ['certificationId' => 'CertCertCertCertCert01', 'certification' => 'Laser cutter']),
            self::line('registration', 'registered', ['eventId' => 'EventEventEventEvent01', 'event' => 'Welding basics']),
            self::line('registration', 'canceled', ['eventId' => 'EventEventEventEvent01', 'event' => 'Welding basics']),
            self::line('registration', 'attended', ['eventId' => 'EventEventEventEvent01', 'event' => 'Welding basics', 'meetingId' => 'MeetingMeetingMeeting1']),
            self::line('registration', 'completed', ['eventId' => 'EventEventEventEvent01', 'event' => 'Welding basics']),
            self::line('registration', 'missed', ['eventId' => 'EventEventEventEvent01', 'event' => 'Wood shop safety']),
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(['limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::ACTIVITY)[0]['query']);
        $page->assertSeeInOrder([
            'data-testid="sectionActivity"', 'data-testid="activity"', '<time',
            'Let in at Laser cutter with badge.',
            'Let in at Wood shop with badge.',
            'Turned away at Lathe: Membership lapsed.',
            'Turned away at a reader: Unknown credential.',
            'Ended a session at Laser cutter (1 h 12 min).',
            'Events: reminder, by email: Delivered.',
            'Broadcast, by text message: Failed. Test.',
            'Invoice INV-1001 raised for $50.00.',
            'Payment PAY-2001 of $25.00 received by cash.',
            'Refund of $10.00 on payment PAY-2001.',
            'Membership started: Standard.',
            'Plan changed from Standard to Family.',
            'Membership canceled: Family.',
            'Membership ended: Family.',
            'Membership lapsed: Standard.',
            'Suspended.',
            'Reinstated.',
            'Signed Shop release, version 3.',
            'A parent or guardian signed Shop release, version 2. It no longer counts.',
            'Record created by Sample Admin.',
            'Record changed by Sample Admin: address, emergency contact.',
            'Record changed by an integration key: display name.',
            'Record changed by Sample Admin.',
            'Another record was merged into this one.',
            'Certified on Laser cutter.',
            'Certification renewed: Laser cutter.',
            'Certification revoked: Laser cutter.',
            'Registered for Welding basics.',
            'Registration canceled: Welding basics.',
            'Checked in at Welding basics.',
            'Completed Welding basics.',
            'Missed Wood shop safety.',
            'data-testid="history"',
        ], false);
        $this->assertSame(32, substr_count((string) $page->getContent(), 'data-testid="activityLine"'));
        $page->assertDontSee('membershipLapsed')->assertDontSee('events.reminder')->assertDontSee('updated at')->assertDontSee('created at');
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        self::assertNothingInline($page);
    }

    public function test_a_tool_session_says_how_long_it_ran_or_since_when_it_is_open_and_links_to_its_tool(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView, PermissionKey::AccessToolView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([
            self::line('toolSession', 'open', ['toolId' => 'ToolToolToolToolTool01', 'tool' => 'Laser cutter']),
            self::line('toolSession', 'ended', ['toolId' => 'ToolToolToolToolTool01', 'tool' => 'Laser cutter', 'seconds' => '4320', 'endReason' => 'done']),
            self::line('toolSession', 'ended', ['seconds' => '30', 'endReason' => 'timeUp']),
        ], null, ['scan', 'toolSession']));

        $page = $this->get(self::PAGE)->assertOk();

        $since = CarbonImmutable::now('UTC')->modify('-1 hour')->setTimezone(new \DateTimeZone(self::ZONE))->format('g:i A');
        $page->assertSeeInOrder(['>Tool sessions</a>', 'Using Laser cutter since '.$since.'.', 'View tool', 'Used Laser cutter for 1 h 12 min.', 'View tool', 'Used a tool for under 1 min.'], false);
        $page->assertSee('href="http://localhost/admin/tools/ToolToolToolToolTool01" data-testid="activityLink">View tool</a>', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="activityLink"'), 'A line naming no tool has no link.');
    }

    public function test_tool_sessions_held_back_until_the_caller_confirms_it_is_them_say_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, [...self::activity([], null, ['toolSession', 'membership']), 'waitingOnReauthentication' => ['toolSession']]);

        $this->get(self::PAGE)->assertOk()->assertSee('Tool sessions are shown once you confirm it is you.');
    }

    public function test_a_value_with_no_sentence_is_said_in_general_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([self::line('payment', 'disputed', ['amount' => '2500', 'currency' => 'USD'])]));

        $this->get(self::PAGE)->assertOk()->assertSee('Payments: something this page cannot describe yet.')->assertDontSee('disputed');
    }

    public function test_a_line_links_to_its_record_where_the_caller_may_open_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView, PermissionKey::MoneyInvoiceView, PermissionKey::MoneyInvoiceMineView, PermissionKey::MoneyPaymentView, PermissionKey::MoneyChargeView, PermissionKey::MoneyRefundOrderView, PermissionKey::CertificationsCertificationView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::linkedLines());

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder([
            'href="http://localhost/admin/invoices/InvoiceInvoiceInvoice1" data-testid="activityLink">View invoice</a>',
            'href="http://localhost/admin/payments/PaymentPaymentPayment1" data-testid="activityLink">View payment</a>',
            'href="http://localhost/admin/payments/PaymentPaymentPayment1" data-testid="activityLink">View payment</a>',
            'href="http://localhost/admin/events/EventEventEventEvent01" data-testid="activityLink">View event</a>',
            'href="http://localhost/admin/certifications/CertCertCertCertCert01" data-testid="activityLink">View certification</a>',
            'href="http://localhost/admin/people/ByByByByByByByByByBy01" data-testid="activityLink">View person</a>',
        ], false);
        $this->assertSame(6, substr_count((string) $page->getContent(), 'data-testid="activityLink"'), 'A line with no admin page of its own, or whose maker is not named, has no link.');
    }

    public function test_a_lines_link_is_drawn_disabled_where_the_caller_may_not_open_its_record(): void
    {
        $this->holding(PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::linkedLines());
        // The caller's own record says they are nothing to the maker of a change, so its page is not theirs to open.
        $this->api->answer('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME));

        $page = $this->get(self::PAGE)->assertOk();

        $html = (string) $page->getContent();
        $this->assertSame(1, preg_match_all('#<a [^>]*data-testid="activityLink">#', $html), 'Only the event, which every admin reads, is linked.');
        $page->assertSee('href="http://localhost/admin/events/EventEventEventEvent01" data-testid="activityLink">View event</a>', false);
        foreach (['View invoice', 'View payment', 'View certification', 'View person'] as $label) {
            $this->assertMatchesRegularExpression('#<button type="button"[^>]*\sdisabled title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="activityLink">'.$label.'<span#', $html, $label.' is drawn disabled.');
        }
        $this->assertSame(5, preg_match_all('#<button [^>]*data-testid="activityLink">#', $html), 'Each other line that has a page draws its link, disabled.');
    }

    public function test_the_types_offered_are_links_that_each_send_their_type_and_keep_the_pages_other_lists(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([], null, ['message', 'payment', 'registration']));

        $page = $this->get(self::PAGE.'?registrationsCursor=two&types=payment&activityCursor=old')->assertOk();

        $this->assertSame(['types' => 'payment', 'cursor' => 'old', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::ACTIVITY)[0]['query']);
        $target = 'data-mh-target="'.ShowPerson::PAGED.'"';
        $page->assertSeeInOrder([
            'data-testid="activityTypes"',
            'href="http://localhost'.self::PAGE.'?registrationsCursor=two" '.$target.' >All</a>',
            'href="http://localhost'.self::PAGE.'?registrationsCursor=two&amp;types=message" '.$target.' >Messages</a>',
            'href="http://localhost'.self::PAGE.'?registrationsCursor=two&amp;types=payment" '.$target.'  aria-current="true" >Payments</a>',
            'href="http://localhost'.self::PAGE.'?registrationsCursor=two&amp;types=registration" '.$target.' >Registrations</a>',
        ], false);
    }

    public function test_older_sends_the_cursor_and_keeps_the_type(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([self::line('membership', 'suspended', [])], 'activityTwo', ['membership']));

        $page = $this->get(self::PAGE.'?types=membership')->assertOk();

        $page->assertSee('href="http://localhost'.self::PAGE.'?types=membership&amp;activityCursor=activityTwo" rel="next" data-mh-target="'.ShowPerson::PAGED.'" data-testid="activityOlder">Older</a>', false);
    }

    public function test_older_is_drawn_only_where_there_is_a_later_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([self::line('membership', 'suspended', [])]));

        $this->get(self::PAGE)->assertOk()->assertSee('Suspended.')->assertDontSee('data-testid="activityOlder"', false);
    }

    public function test_scans_held_back_until_the_caller_confirms_it_is_them_say_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, [...self::activity([self::line('membership', 'suspended', [])], null, ['scan', 'membership']), 'waitingOnReauthentication' => ['scan']]);

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="activityTypes"', 'data-testid="activityWaiting"', 'Scans at doors and machines are shown once you confirm it is you.', 'Suspended.'], false);
    }

    public function test_held_back_lines_offer_confirm_its_you_which_asks_the_dialog_only_when_pressed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->always('GET', self::ACTIVITY, 200, [...self::activity([self::line('membership', 'suspended', [])], null, ['scan', 'membership']), 'waitingOnReauthentication' => ['scan']]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ContractAnswers::begunReauthentication());

        $html = (string) $this->get(self::PAGE.'?registrationsCursor=two')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#href="'.preg_quote('http://localhost'.self::PAGE.'?registrationsCursor=two&amp;'.PersonActivityReader::CONFIRM.'=1#'.PersonSections::ACTIVITY, '#').'" data-mh-page(="")? data-testid="activityConfirm">Confirm it\'s you</a>#', $html, 'The button keeps the page\'s lists.');
        $this->assertStringNotContainsString('data-testid="confirmDialog"', $html);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Opening the page asks no dialog.');

        $this->get(self::PAGE.'?'.PersonActivityReader::CONFIRM.'=1')->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('Suspended.');
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun);
        $this->assertSame(['operationId' => PersonActivityReader::CONFIRMED_BY, 'pathParameters' => []], $begun[0]['body']);
    }

    public function test_no_line_held_back_draws_no_confirm_and_the_ask_alone_opens_no_dialog(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([self::line('membership', 'suspended', [])], null, ['scan', 'membership']));

        $this->get(self::PAGE.'?'.PersonActivityReader::CONFIRM.'=1')->assertOk()->assertDontSee('data-testid="activityConfirm"', false)->assertDontSee('data-testid="confirmDialog"', false);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_narrowed_to_held_back_scans_the_list_does_not_say_nothing_yet(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, [...self::activity([], null, ['scan', 'membership']), 'waitingOnReauthentication' => ['scan']]);

        $this->get(self::PAGE.'?types=scan')->assertOk()->assertSee('Scans at doors and machines are shown once you confirm it is you.')->assertDontSee('Nothing yet.');
    }

    public function test_any_type_held_back_is_named_in_its_own_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, [...self::activity([], null, ['scan', 'payment', 'membership']), 'waitingOnReauthentication' => ['scan', 'payment']]);

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['Scans at doors and machines are shown once you confirm it is you.', 'Lines of the type Payments are shown once you confirm it is you.', 'Nothing yet.']);
    }

    public function test_nothing_is_said_of_the_scans_where_none_are_held_back(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([self::line('scan', 'allowed', ['tool' => 'Lathe'])], null, ['scan']));

        $this->get(self::PAGE)->assertOk()->assertSee('Let in at Lathe.')->assertDontSee('data-testid="activityWaiting"', false);
    }

    public function test_no_activity_says_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="activity"', 'Nothing yet.'], false);
    }

    public function test_a_refused_read_is_drawn_in_the_card_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 400, self::refusal('malformed', 'That page of the activity cannot be read.', ['cursor' => 'The cursor is not one this list gave.']));

        $this->get(self::PAGE.'?activityCursor=bad')->assertOk()->assertSeeInOrder(['data-testid="activity"', 'That page of the activity cannot be read.', 'data-testid="history"'], false);
    }

    public function test_the_history_card_is_under_the_activity(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView, PermissionKey::SystemAuditEntryView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="activity"', 'data-testid="history"',
            'href="http://localhost/admin/audit?aboutPersonId='.self::OTHER.'" data-testid="changesToPerson"',
            'href="http://localhost/admin/audit?actorPersonId='.self::OTHER.'" data-testid="changesByPerson"'], false);
    }

    public function test_the_history_cards_links_are_disabled_without_the_permission_to_read_the_trail(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersActivityView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::ACTIVITY, 200, self::activity([]));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'changesToPerson');
        self::assertControlDisabled($page, 'changesByPerson');
    }

    public function test_the_page_of_a_person_the_caller_may_not_see_is_the_apis_refusal_and_reads_no_activity(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->always('GET', self::PERSON, 404, self::refusal('notFound', 'That was not found.'));

        $this->get(self::PAGE)->assertNotFound()->assertSee('That was not found.');
        $this->assertSame([], $this->api->callsTo('GET', self::ACTIVITY));
    }

    /**
     * A page of the person's activity as the API answers it.
     *
     * @param  list<array<string, mixed>>  $items  The lines.
     * @param  ?string  $nextCursor  The cursor of the next page.
     * @param  list<string>  $offered  The types offered.
     * @return array<string, mixed>
     */
    private static function activity(array $items, ?string $nextCursor = null, array $offered = ['scan', 'message', 'invoice', 'payment', 'membership', 'agreement', 'change', 'certification', 'registration']): array
    {
        return [...self::page($items, $nextCursor), 'offeredTypes' => $offered, 'waitingOnReauthentication' => []];
    }

    /**
     * One line of the person's activity as the API answers it, an hour ago.
     *
     * @param  string  $type  Its type.
     * @param  string  $what  What happened.
     * @param  array<string, string>  $facts  Its facts.
     * @param  ?string  $place  Its area.
     * @param  ?string  $byKey  The integration key that asked.
     * @param  string  $recordId  Its record.
     * @return array<string, mixed>
     */
    private static function line(string $type, string $what, array $facts, ?string $place = null, ?string $byKey = null, string $recordId = 'RecordRecordRecordRec1'): array
    {
        return ['etag' => '"r196366b4453b5d482d579b039966fe32"', 'type' => $type, 'what' => $what, 'at' => self::at('-1 hour'), 'recordId' => $recordId, 'facts' => $facts === [] ? new \stdClass : $facts, 'place' => $place, 'byKey' => $byKey];
    }

    /**
     * A page of lines, each of a record the admin has a page of, beside two that have none: a message, and
     * a change whose maker the caller may not see named.
     *
     * @return array<string, mixed>
     */
    private static function linkedLines(): array
    {
        return self::activity([
            self::line('invoice', 'raised', ['reference' => 'INV-1001', 'total' => '5000', 'currency' => 'USD'], null, null, 'InvoiceInvoiceInvoice1'),
            self::line('payment', 'received', ['reference' => 'PAY-2001', 'amount' => '2500', 'currency' => 'USD', 'method' => 'cash'], null, null, 'PaymentPaymentPayment1'),
            self::line('payment', 'refunded', ['amount' => '1000', 'currency' => 'USD', 'paymentId' => 'PaymentPaymentPayment1', 'paymentReference' => 'PAY-2001'], null, null, 'RefundRefundRefundRef1'),
            self::line('registration', 'registered', ['eventId' => 'EventEventEventEvent01', 'event' => 'Welding basics']),
            self::line('certification', 'granted', ['certificationId' => 'CertCertCertCertCert01', 'certification' => 'Laser cutter']),
            self::line('change', 'changed', ['fields' => 'displayName,updatedAt', 'byPersonId' => 'ByByByByByByByByByBy01', 'by' => 'Sample Admin']),
            self::line('change', 'changed', ['fields' => 'displayName,updatedAt', 'byPersonId' => 'ByByByByByByByByByBy02']),
            self::line('message', 'sent', ['notificationKey' => 'events.reminder', 'channel' => 'email', 'status' => 'delivered']),
        ]);
    }
}
