<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\MailingLists\ShowMailingList;
use App\Http\Middleware\AnswerModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\IdempotencyKeys;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers;
use Tests\Support\FixedClock;
use Tests\Support\InPlace;

/**
 * The mailing list pages (docs/design.md MSG-3, MSG-4, MIG-25), with the client faked: the Mailing lists
 * page with each list's type, recipients and status; the form that makes a computed list of a set, with
 * the record a set names chosen from the plans, roles, certifications or events, or a subscribed list
 * open to the public, a refused read drawn disabled, and the idempotency key it draws and sends again
 * after a sending whose outcome is not known; the form that changes one; a list's page with its details
 * and its recipients, paged in place, or a sentence for a person who may not see them; taking a list
 * over from the import and retiring it, each confirmed and redrawn in place; and each control a person
 * who may not manage lists is shown disabled.
 */
final class MailingListsScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** Where the lists are read. */
    private const string LISTS = '/api/v1/mailingLists';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ClockInterface::class, new FixedClock(CarbonImmutable::parse('2030-01-15T12:00:00Z')));
    }

    public function test_the_list_names_each_lists_type_recipients_and_status_and_offers_new(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingList.create', 'messages.mailingList.edit']);
        $this->api->answer('GET', self::LISTS, 200, A::list([
            self::list('news', 'Newsletter', 'subscribed', size: 40),
            self::list('members', 'All members', 'computed', ['set' => 'goodStanding', 'record' => null], size: 120),
            self::list('old', 'Old announcements', 'subscribed', retiredAt: A::MOMENT),
            self::list('imported', 'Imported announcements', 'subscribed', inCharge: 'source'),
        ], 'nextPage'));

        $page = $this->get('/admin/mailingLists');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Mailing lists');
        $page->assertSeeInOrder(['Name', 'Type', 'Recipients', 'Status']);
        $page->assertSeeInOrder(['Newsletter', 'Subscribed', '40', 'In use', 'All members', 'Computed', '120', 'In use', 'Old announcements', 'Retired', 'Imported announcements', 'Managed by the import']);
        $page->assertSee('href="http://localhost/admin/mailingLists/'.A::id('news').'"', false);
        $page->assertSee('href="http://localhost/admin/mailingLists/new" data-mh-modal data-mh-target="mailingListsList"', false);
        $page->assertSee('data-mh-target="mailingListsList"', false)->assertSee('cursor=nextPage', false);
        InPlace::part((string) $page->getContent(), 'mailingListsList');
    }

    public function test_a_person_who_may_not_manage_lists_is_shown_each_change_disabled(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingListMember.view']);
        $this->api->answer('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed')]));

        self::assertControlDisabled($this->get('/admin/mailingLists'), 'newMailingList');
        $this->assertControlsDisabledNotLeftOut('/admin/mailingLists', [PermissionKey::MessagesMailingListView], function (): void {
            $this->api->answer('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed')]));
        });
        foreach (['news' => 'system', 'imported' => 'source'] as $word => $charge) {
            $this->assertControlsDisabledNotLeftOut('/admin/mailingLists/'.A::id($word), [PermissionKey::MessagesMailingListView], function () use ($word, $charge): void {
                $this->api->answer('GET', self::LISTS.'/'.A::id($word), 200, self::list($word, 'A list', 'subscribed', inCharge: $charge));
                $this->api->answer('GET', self::LISTS.'/'.A::id($word).'/members', 200, A::list([]));
            });
        }
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $page = $this->get('/admin/mailingLists/'.A::id('news'));
        foreach (['editMailingList', 'retireMailingList'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $this->api->answer('GET', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported', 'subscribed', inCharge: 'source'));
        self::assertControlDisabled($this->get('/admin/mailingLists/'.A::id('imported')), 'takeOverMailingList');
    }

    public function test_a_person_whose_role_does_not_view_the_lists_is_refused_the_list_and_the_api_is_not_asked(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view']);
        $this->api->fallback('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed', openToPublic: true)]));

        $page = $this->get('/admin/mailingLists');

        self::assertAdminPage($page, 403);
        $page->assertSee('data-code="permissionMissing"', false)->assertSee('You do not have permission to do that.')->assertDontSee('Newsletter');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS), 'The list is not asked for what the page would not draw.');
    }

    public function test_an_admin_whose_roles_powers_have_lapsed_is_led_to_the_second_factor_and_never_shown_the_public_lists(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->sessionId, ['messages.mailingList.view']));
        $this->api->fallback('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed', openToPublic: true)]));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $refused = $this->get('/admin/mailingLists');

        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertDontSee('Newsletter');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS));
    }

    public function test_the_new_form_offers_each_set_in_its_words_and_the_records_of_each_type(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices();

        $form = $this->get('/admin/mailingLists/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['New mailing list', 'Name', 'Description', 'Type', 'Computed', 'Subscribed', 'People', 'Members in good standing', 'The holders of one certification', 'Instructors']);
        $form->assertSee('name="type" value="computed" checked', false);
        $form->assertSeeInOrder(['Plan', 'Monthly plan', 'Role', 'Front desk', 'Certification', 'Laser cutter', 'Event', 'Intro to welding, 20 Jan 2030', 'Course', 'Lathe basics', 'Open to the public', 'Create mailing list']);
        $form->assertDontSee('Old saw')->assertDontSee('Old forge');
        $form->assertSee('The people who completed one course')->assertSee('data-mh-shown-when="set:completedCourse"', false);
        $form->assertSee('data-mh-shown-when="set:certificationHolders"', false)->assertSee('data-mh-shown-when="type:subscribed"', false);
        $this->assertSame(['from' => '2029-12-16', 'until' => '2030-03-18', 'limit' => '200'], array_intersect_key($this->api->callsTo('GET', '/api/v1/events')[0]['query'], ['from' => 1, 'until' => 1, 'limit' => 1]));
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $form->getContent());
    }

    public function test_a_computed_list_is_made_of_a_set_with_the_record_of_its_type_or_with_none_and_goes_to_its_page(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $chosen = ['onPlan' => ['planId', 'plan'], 'roleHolders' => ['roleId', 'role'], 'certificationHolders' => ['certificationId', 'laser'], 'eventRegistrants' => ['eventId', 'weld'], 'completedCourse' => ['courseId', 'lathe'], 'goodStanding' => null];
        foreach ($chosen as $set => $record) {
            $this->api->answer('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
            $this->api->answer('POST', self::LISTS, 201, self::list('made', 'Made', 'computed', ['set' => $set, 'record' => null]));
            $fields = ['name' => 'Made', 'description' => '', 'type' => 'computed', 'set' => $set, 'planId' => A::id('plan'), 'roleId' => A::id('role'), 'certificationId' => A::id('laser'), 'eventId' => A::id('weld'), 'courseId' => A::id('lathe'), IdempotencyKeys::FIELD => self::KEY];

            $this->post('/admin/mailingLists', $fields)->assertRedirect('/admin/mailingLists/'.A::id('made'));

            $peopleSet = $record === null ? ['set' => $set] : ['set' => $set, 'recordId' => A::id($record[1])];
            $this->assertSame(['name' => 'Made', 'type' => 'computed', 'peopleSet' => $peopleSet], array_slice($this->api->callsTo('POST', self::LISTS), -1)[0]['body'], $set);
        }
        $this->assertSame('Made was created.', session('admin.done'));
        $this->assertSame(self::KEY, $this->api->callsTo('POST', self::LISTS)[0]['headers']['Idempotency-Key']);
    }

    public function test_a_subscribed_list_open_to_the_public_is_made_with_no_set(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->api->answer('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->answer('POST', self::LISTS, 201, self::list('news', 'Newsletter', 'subscribed', openToPublic: true));

        $this->post('/admin/mailingLists', ['name' => 'Newsletter', 'description' => 'News once a month.', 'type' => 'subscribed', 'set' => 'onPlan', 'openToPublic' => '1', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect('/admin/mailingLists/'.A::id('news'));

        $this->assertSame(['name' => 'Newsletter', 'type' => 'subscribed', 'description' => 'News once a month.', 'openToPublic' => true], $this->api->callsTo('POST', self::LISTS)[0]['body']);
    }

    public function test_a_set_that_names_a_record_with_none_chosen_is_not_sent(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices();

        $this->assertBackWithRefusal($this->post('/admin/mailingLists', ['name' => 'Laser people', 'type' => 'computed', 'set' => 'certificationHolders', 'certificationId' => '', IdempotencyKeys::FIELD => self::KEY]),
            '/admin/mailingLists/new', 'Choose the certification.', 'mailingList-certificationId');
        $this->assertSame([], $this->api->callsTo('POST', self::LISTS));
    }

    public function test_a_read_the_form_needs_that_is_refused_draws_its_field_disabled(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices(rolesRefused: true);

        $form = (string) $this->get('/admin/mailingLists/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<select class="form-select" id="mailingList-roleId" disabled#', $form);
        $this->assertStringContainsString('You can&#039;t see roles.', $form);
        $this->assertStringNotContainsString('name="roleId"', $form);
        $this->assertStringContainsString('name="planId"', $form);
    }

    public function test_a_refusal_goes_back_to_the_form_in_the_apis_words_and_an_unsure_one_keeps_its_key(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices();
        $this->api->answer('POST', self::LISTS, 422, A::refusal('unknownReference', 'That certification is not on record.', ['peopleSet.recordId' => 'Not on record.']));
        $this->api->answer('POST', self::LISTS, 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));
        $fields = ['name' => 'Laser people', 'type' => 'computed', 'set' => 'certificationHolders', 'certificationId' => A::id('gone'), IdempotencyKeys::FIELD => self::KEY];

        $this->assertBackWithRefusal($this->post('/admin/mailingLists', $fields), '/admin/mailingLists/new', 'That certification is not on record.');
        $this->post('/admin/mailingLists', $fields)->assertRedirect('/admin/mailingLists/new');

        $this->get('/admin/mailingLists/new')->assertSee('value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.');
    }

    public function test_an_edit_goes_with_the_tag_it_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_list_as_it_stands(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingList.create', 'messages.mailingList.edit']);
        $drawn = '"raa20a4fd88512d404a622f9eba6368d4"';
        $edit = url('/admin/mailingLists/'.A::id('news').'/edit');
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $this->api->answer('PATCH', self::LISTS.'/'.A::id('news'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, ['etag' => '"r0000000000000000000000000000beef"'] + self::list('news', 'News and notes', 'subscribed'));

        $this->get($edit)->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
        $this->call('PATCH', '/admin/mailingLists/'.A::id('news'), ['etag' => $drawn, 'name' => 'The newsletter'], [], [], InPlace::fromModal(url('/admin/mailingLists/'.A::id('news'))))->assertRedirect($edit);

        $this->assertSame($drawn, $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'))[0]['headers']['If-Match'] ?? null);
        $form = $this->get($edit)->assertOk();
        $form->assertSeeInOrder(['Edit News and notes', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $form->assertSee('value="The newsletter"', false)->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
    }

    public function test_editing_a_list_starts_from_what_it_says_and_redraws_its_details_in_place(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingList.create', 'messages.mailingList.edit']);
        $page = url('/admin/mailingLists/'.A::id('news'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', openToPublic: true, description: 'News.'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', openToPublic: true));
        $this->api->answer('PATCH', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'The newsletter', 'subscribed'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'The newsletter', 'subscribed'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news').'/members', 200, A::list([]));

        $form = $this->get('/admin/mailingLists/'.A::id('news').'/edit');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Edit Newsletter', 'The type and the people are fixed once the list is made.', 'Name', 'Description', 'News.', 'Open to the public', 'Save']);
        $form->assertSee('value="Newsletter"', false)->assertSee('name="openToPublic" value="1" checked', false)->assertDontSee('name="type"', false)->assertDontSee(IdempotencyKeys::FIELD);
        $this->call('PATCH', '/admin/mailingLists/'.A::id('news'), ['etag' => self::TAG, 'name' => 'The newsletter', 'description' => 'News.'], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowMailingList::PARTS))->assertOk()->getContent();

        $this->assertSame(['name' => 'The newsletter', 'description' => 'News.', 'openToPublic' => false], $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'))[0]['body']);
        $this->assertStringContainsString('The newsletter', InPlace::parts($html, ShowMailingList::PARTS)['mailingListHead']);
        InPlace::part($html, 'mailingListDetails');
        $this->assertStringContainsString('data-mh-notice data-testid="done">The newsletter was changed.</div>', $html);
    }

    public function test_a_list_page_shows_its_details_and_its_recipients_with_their_people_paged_in_place(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingListMember.view', 'messages.mailingList.create', 'messages.mailingList.edit']);
        $id = A::id('laser');
        $this->api->answer('GET', self::LISTS.'/'.$id, 200, self::list('laser', 'Laser people', 'computed', ['set' => 'certificationHolders', 'record' => ['id' => A::id('cert'), 'etag' => '"rf6572dd0ba4f5d5ce8a9256f2c6cb8d2"', 'name' => 'Laser cutter']], size: 2, description: 'Who may use the laser.'));
        $this->api->answer('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->answer('GET', self::LISTS.'/'.$id.'/members', 200, A::list([
            ['etag' => '"r44a22a7b84c472ab6783e988601a0bcd"', 'address' => 'alex@example.org', 'person' => A::personSummary('alex', 'Alex Sample')],
            ['etag' => '"rf51d0d682f40ef7f684d74de56ef9c6f"', 'address' => 'sub@example.org', 'person' => null],
        ], 'nextAddress'));
        $this->api->answer('GET', self::LISTS.'/'.$id, 200, self::list('laser', 'Laser people', 'computed', ['set' => 'certificationHolders', 'record' => null]));
        $this->api->answer('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->answer('GET', self::LISTS.'/'.$id.'/members', 200, A::list([]));

        $page = $this->get('/admin/mailingLists/'.$id.'?cursor=here');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Laser people', 'Edit', 'Retire', 'Details', 'Description', 'Who may use the laser.', 'Type', 'Computed', 'People', 'The holders of one certification: Laser cutter', 'Created', 'Status', 'In use']);
        $page->assertSeeInOrder(['Recipients', '2 recipients', 'Email address', 'Person', 'alex@example.org', 'Alex Sample', 'sub@example.org', '—']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('alex').'"', false)->assertDontSee('Take over from the import');
        $this->assertSame('here', $this->api->callsTo('GET', self::LISTS.'/'.$id.'/members')[0]['query']['cursor'] ?? null);
        $recipients = InPlace::part((string) $page->getContent(), ShowMailingList::RECIPIENTS);
        $this->assertStringContainsString('cursor=nextAddress" rel="next" data-testid="nextPage" data-mh-target="mailingListRecipients"', $recipients);

        $this->get('/admin/mailingLists/'.$id)->assertSee('The holders of one certification: the record is no longer on record');
    }

    public function test_a_person_who_may_not_see_who_is_on_a_list_is_told_so(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', openToPublic: true));

        $page = $this->get('/admin/mailingLists/'.A::id('news'))->assertOk();

        $page->assertSeeInOrder(['Open to the public', 'Yes', 'Recipients', 'You can\'t see who is on this list.'])->assertDontSee('Email address');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS.'/'.A::id('news').'/members'));
    }

    public function test_a_list_in_the_imports_charge_is_taken_over_in_place_once_confirmed(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingList.create', 'messages.mailingList.edit']);
        $page = url('/admin/mailingLists/'.A::id('imported'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported announcements', 'subscribed', inCharge: 'source'));
        $this->api->answer('PATCH', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported announcements', 'subscribed'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported announcements', 'subscribed'));

        $shown = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/mailingLists/'.A::id('imported').'/takeOver', ['etag' => self::TAG], [], [], InPlace::pressed(ShowMailingList::PARTS, $page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowMailingList::PARTS))->getContent();

        $head = InPlace::part($shown, 'mailingListHead');
        $this->assertStringContainsString('The import keeps this list. Nothing is sent to it until it is taken over.', $head);
        $this->assertStringContainsString('Take over Imported announcements from the import?', $head);
        $this->assertStringContainsString('From then on the list is kept here, and the import no longer changes it.', $head);
        $this->assertStringContainsString('data-mh-target="mailingListHead mailingListDetails"', $head);
        $this->assertStringNotContainsString('data-testid="editMailingList"', $head);
        $this->assertSame(['inCharge' => 'system'], $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('imported'))[0]['body']);
        $this->assertStringNotContainsString('The import keeps this list.', InPlace::part($html, 'mailingListHead'));
        $this->assertStringContainsString('In use', InPlace::part($html, 'mailingListDetails'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Imported announcements is now kept here. The import no longer changes it.</div>', $html);
    }

    public function test_a_list_is_retired_in_place_once_confirmed_and_a_refusal_is_said_in_the_apis_words(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingList.create', 'messages.mailingList.edit']);
        $page = url('/admin/mailingLists/'.A::id('news'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $this->api->answer('PATCH', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', retiredAt: A::MOMENT));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', retiredAt: A::MOMENT));
        $this->api->answer('PATCH', self::LISTS.'/'.A::id('news'), 422, A::refusal('inChargeElsewhere', 'The import keeps this list. Take it over before you change it.'));
        $this->api->answer('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', retiredAt: A::MOMENT));

        $shown = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/mailingLists/'.A::id('news').'/retire', ['etag' => self::TAG], [], [], InPlace::pressed(ShowMailingList::PARTS, $page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowMailingList::PARTS))->getContent();
        $refused = $this->call('POST', '/admin/mailingLists/'.A::id('news').'/retire', ['etag' => self::TAG], [], [], ['HTTP_REFERER' => $page]);

        $this->assertStringContainsString('Retire Newsletter?', $shown);
        $this->assertStringContainsString('Nothing more is sent to it.', $shown);
        $this->assertSame(['retired' => true], $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'))[0]['body']);
        $this->assertStringContainsString('Retired', InPlace::part($html, 'mailingListDetails'));
        $head = InPlace::part($html, 'mailingListHead');
        $this->assertStringNotContainsString('retireMailingList', $head);
        $this->assertStringNotContainsString('editMailingList', $head);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Newsletter was retired. Nothing more is sent to it.</div>', $html);
        $refused->assertRedirect($page);
        $this->get($page)->assertSee('The import keeps this list. Take it over before you change it.');
    }

    /**
     * Script the reads the new form makes, for every call: the sets, the plans, the roles, the certifications,
     * the events and the courses, with the roles refused where asked.
     *
     * @param  bool  $rolesRefused  Whether the roles' read is refused for want of the permission.
     */
    private function scriptChoices(bool $rolesRefused = false): void
    {
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([
            ['id' => A::id('plan'), 'etag' => '"r200d14e7b8ad87f311041d4abbc1fe26"', 'name' => 'Monthly plan', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
                'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []],
        ]));
        if ($rolesRefused) {
            $this->api->fallback('GET', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You do not have permission to do that.', [], 'system.role.view', 'system.role.mine.view'));
        } else {
            $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('role', 'Front desk')]));
        }
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser cutter'), self::certification('saw', 'Old saw', A::MOMENT)]));
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([CalendarAnswers::event('weld', 'Intro to welding', new \DateTimeImmutable('2030-01-20T18:00:00Z'))]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([self::course('lathe', 'Lathe basics'), self::course('forge', 'Old forge', A::MOMENT)]));
    }

    /**
     * The sets of people as listPeopleSets answers them.
     *
     * @return list<array<string, mixed>>
     */
    private static function sets(): array
    {
        return [
            ['etag' => '"rf718d6d2498fc7e45d335a08cd264031"', 'set' => 'goodStanding', 'recordType' => null, 'words' => 'members in good standing'],
            ['etag' => '"r0a83490223f73787548c880356092acf"', 'set' => 'goodStandingOrGrace', 'recordType' => null, 'words' => 'members'],
            ['etag' => '"r22f6c92ce5aefdca464bda080a284744"', 'set' => 'onPlan', 'recordType' => 'plan', 'words' => 'members on one plan'],
            ['etag' => '"rdda56d3e8b6d51e970973b5cea3dbb9a"', 'set' => 'roleHolders', 'recordType' => 'role', 'words' => 'the holders of one role'],
            ['etag' => '"rfae08d141a819486ea772a9535fb341d"', 'set' => 'certificationHolders', 'recordType' => 'certification', 'words' => 'the holders of one certification'],
            ['etag' => '"r0cc2c53c1fdbeb0627ab7e3601f1496d"', 'set' => 'eventRegistrants', 'recordType' => 'event', 'words' => 'the people registered for one event'],
            ['etag' => '"r72e92c21999a5e94cff67f56eebb4f11"', 'set' => 'instructors', 'recordType' => null, 'words' => 'instructors'],
            ['etag' => '"r8e97dce46953048dc43ebeb15e9e8347"', 'set' => 'completedCourse', 'recordType' => 'course', 'words' => 'the people who completed one course'],
        ];
    }

    /**
     * A certification as listCertifications answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was retired; null while it is in use.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"raa20a4fd88512d404a622f9eba6368d4"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A course as listCourses answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was retired; null while it is offered.
     * @return array<string, mixed>
     */
    private static function course(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"raa20a4fd88512d404a622f9eba6368d4"', 'name' => $name, 'description' => '', 'memberPrice' => null, 'nonmemberPrice' => null, 'materialsFee' => null, 'lengthSeconds' => null, 'seats' => null,
            'categories' => [], 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]], 'agreementsAsked' => false,
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [], 'instructorCertification' => null, 'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false,
            'nextClass' => null, 'yours' => null, 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A mailing list as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  string  $type  `computed` or `subscribed`.
     * @param  ?array<string, mixed>  $peopleSet  The set a computed list follows, with its record; null for a subscribed list.
     * @param  string  $inCharge  `system` or `source`.
     * @param  ?string  $retiredAt  When it was retired; null while it is in use.
     * @param  bool  $openToPublic  Whether the public may ask to join it.
     * @param  int  $size  How many it reaches.
     * @param  string  $description  What it is for.
     * @return array<string, mixed> A set or a retirement the list does not have is left out, as the API leaves it out.
     */
    private static function list(string $word, string $name, string $type, ?array $peopleSet = null, string $inCharge = 'system', ?string $retiredAt = null, bool $openToPublic = false, int $size = 3, string $description = ''): array
    {
        $takesSignUps = $type === 'subscribed' && $openToPublic && $retiredAt === null && $inCharge === 'system';

        return array_filter([
            'id' => A::id($word),
            'etag' => '"raa20a4fd88512d404a622f9eba6368d4"', 'name' => $name, 'description' => $description, 'takesSignUps' => $takesSignUps, 'type' => $type, 'peopleSet' => $peopleSet, 'openToPublic' => $openToPublic,
            'inCharge' => $inCharge, 'size' => $size, 'createdAt' => A::MOMENT, 'retiredAt' => $retiredAt,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
