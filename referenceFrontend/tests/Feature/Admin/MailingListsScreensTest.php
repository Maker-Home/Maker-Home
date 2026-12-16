<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\MailingLists\ShowMailingList;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Psr\Clock\ClockInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers;
use Tests\Support\FixedClock;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The mailing list pages (docs/design.md MSG-3, MSG-4, MIG-25, ADM-1, D317), with the client faked: the Mailing
 * lists page with each list's type, recipients and status, each row leading to its page with the list's
 * address; New mailing list, a page that is its form, which makes a computed list of a set, with the record a
 * set names chosen from the plans, roles, certifications or sessions, or a subscribed list open to the public,
 * a refused read drawn disabled, and the idempotency key it draws and sends again after a sending whose
 * outcome is not known; a list's page, which is its form under the record head, stepping through the list,
 * saved by Save with its version tag, a form sent as drawn calling nothing, with its recipients paged in
 * place after the form, or a sentence for a person who may not see them; taking a list over from the import
 * and deleting it from More, each confirmed and redrawn in place, keeping where the page was opened from;
 * and each control a person who may not manage lists is shown disabled.
 */
final class MailingListsScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"raa20a4fd88512d404a622f9eba6368d4"';

    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** Where the lists are read. */
    private const string LISTS = '/api/v1/mailingLists';

    /** Where the list of mailing lists opened a page from, as its query keeps it. */
    private const string FROM = '/admin/mailing-lists?cursor=second';

    /** Every permission of the mailing lists. */
    private const array ALL = ['messages.mailingList.view', 'messages.mailingList.create', 'messages.mailingList.edit', 'messages.mailingListMember.view'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ClockInterface::class, new FixedClock(CarbonImmutable::parse('2030-01-15T12:00:00Z')));
    }

    public function test_the_list_names_each_lists_type_recipients_and_status_and_each_row_leads_to_its_page_with_the_lists_address(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->respond('GET', self::LISTS, 200, A::list([
            self::list('news', 'Newsletter', 'subscribed', size: 40),
            self::list('members', 'All members', 'computed', ['set' => 'goodStanding', 'record' => null], size: 120),
            self::list('old', 'Old announcements', 'subscribed', retiredAt: A::MOMENT),
            self::list('imported', 'Imported announcements', 'subscribed', inCharge: 'source'),
        ], 'nextPage'));

        $page = $this->get('/admin/mailing-lists?cursor=second');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Mailing lists');
        $page->assertSeeInOrder(['Name', 'Type', 'Recipients', 'Status']);
        $page->assertSeeInOrder(['Newsletter', 'Subscribed', '40', 'In use', 'All members', 'Computed', '120', 'In use', 'Old announcements', 'Retired', 'Imported announcements', 'Managed by the import']);
        $page->assertSee('href="http://localhost/admin/mailing-lists/'.A::id('news').'?'.ListUrl::FIELD.'='.rawurlencode(self::FROM).'"', false);
        $page->assertSee('href="http://localhost/admin/mailing-lists/new" data-testid="newMailingList"', false);
        $page->assertSee('data-mh-target="mailingListsList"', false)->assertSee('cursor=nextPage', false);
        $this->assertSame('second', $this->api->callsTo('GET', self::LISTS)[0]['query']['cursor'] ?? null);
        InPlace::part((string) $page->getContent(), 'mailingListsList');
    }

    public function test_a_person_who_may_not_manage_lists_is_shown_each_change_disabled(): void
    {
        $this->signInHolding(['messages.mailingList.view', 'messages.mailingListMember.view']);
        $this->api->respond('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed')]));

        self::assertControlDisabled($this->get('/admin/mailing-lists'), 'newMailingList');
        $this->assertControlsDisabledNotLeftOut('/admin/mailing-lists', [PermissionKey::MessagesMailingListView], function (): void {
            $this->api->respond('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed')]));
        });
        foreach (['news' => 'system', 'imported' => 'source'] as $word => $charge) {
            $this->assertControlsDisabledNotLeftOut('/admin/mailing-lists/'.A::id($word), [PermissionKey::MessagesMailingListView], function () use ($word, $charge): void {
                $this->api->respond('GET', self::LISTS.'/'.A::id($word), 200, self::list($word, 'A list', 'subscribed', inCharge: $charge));
                $this->api->respond('GET', self::LISTS.'/'.A::id($word).'/members', 200, A::list([]));
            }, ['discard', 'discardItem']);
        }
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $page = (string) $this->get('/admin/mailing-lists/'.A::id('news'))->assertOk()->getContent();
        $head = InPlace::part($page, 'mailingListHead');
        InPlace::assertDisabledIn($head, 'save');
        InPlace::assertDisabledIn($head, 'retireMailingList');
        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="mailingListFields">\s*<div class="form-hint mb-3" data-testid="mailingListNoPermission">'.preg_quote(NoPermission::WORDS, '#').'</div>#', $page);
        $this->api->respond('GET', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported', 'subscribed', inCharge: 'source'));
        InPlace::assertDisabledIn(InPlace::part((string) $this->get('/admin/mailing-lists/'.A::id('imported'))->getContent(), 'mailingListHead'), 'takeOverMailingList');
        $this->scriptChoices();
        $new = (string) $this->get('/admin/mailing-lists/new')->assertOk()->getContent();
        InPlace::assertDisabledIn(InPlace::part($new, 'mailingListNewHead'), 'save');
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields">', $new, 'New mailing list draws its fields disabled.');
    }

    public function test_a_person_whose_role_does_not_view_the_lists_is_refused_the_list_and_the_api_is_not_asked(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view']);
        $this->api->fallback('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed', openToPublic: true)]));

        $page = $this->get('/admin/mailing-lists');

        self::assertAdminPage($page, 403);
        $page->assertSee('data-code="permissionMissing"', false)->assertSee('You do not have permission to do that.')->assertDontSee('Newsletter');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS), 'The list is not asked for what the page would not draw.');
    }

    public function test_an_admin_whose_roles_powers_have_lapsed_is_led_to_the_second_factor_and_never_shown_the_public_lists(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->signInSessionId, ['messages.mailingList.view']));
        $this->api->fallback('GET', self::LISTS, 200, A::list([self::list('news', 'Newsletter', 'subscribed', openToPublic: true)]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $refused = $this->get('/admin/mailing-lists');

        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertDontSee('Newsletter');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS));
    }

    public function test_new_mailing_list_is_a_page_under_the_head_that_offers_each_set_in_its_words_and_the_records_of_each_type(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices();

        $form = $this->get('/admin/mailing-lists/new');

        self::assertAdminPage($form);
        $html = (string) $form->getContent();
        $head = InPlace::part($html, 'mailingListNewHead');
        $this->assertStringContainsString('href="http://localhost/admin/mailing-lists" title="Back to Mailing lists" data-testid="back"', $head);
        $this->assertMatchesRegularExpression('#form="mailingListNewForm"[^>]*>\s*Create\s*<#', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head, 'A new record\'s page has no Discard.');
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'It is a page, no modal.');
        $this->assertMatchesRegularExpression('#<form id="mailingListNewForm"[^>]*action="http://localhost/admin/mailing-lists"[^>]*data-mh-page#', $html);
        $form->assertSeeInOrder(['New mailing list', 'Name', 'Description', 'Type', 'Computed', 'Subscribed', 'People', 'Members in good standing', 'The holders of one certification', 'Instructors']);
        $form->assertSee('name="type" value="computed" required checked', false);
        $form->assertSeeInOrder(['Plan', 'Monthly plan', 'Role', 'Front desk', 'Certification', 'Laser engraver', 'Event', 'Intro to welding, 20 Jan 2030', 'Program', 'Lathe basics', 'Open to the public']);
        $form->assertDontSee('Old saw')->assertDontSee('Old forge');
        $form->assertSee('The people who completed one program')->assertSee('data-mh-shown-when="set:completedProgram"', false);
        $form->assertSee('data-mh-shown-when="set:certificationHolders"', false)->assertSee('data-mh-shown-when="type:subscribed"', false);
        $this->assertSame(['from' => '2029-12-16', 'until' => '2030-03-18', 'limit' => '200'], array_intersect_key($this->api->callsTo('GET', '/api/v1/sessions')[0]['query'], ['from' => 1, 'until' => 1, 'limit' => 1]));
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', $html);
    }

    public function test_a_computed_list_is_made_of_a_set_with_the_record_of_its_type_or_with_none_and_goes_to_its_page(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $chosen = ['onPlan' => ['planId', 'plan'], 'roleHolders' => ['roleId', 'role'], 'certificationHolders' => ['certificationId', 'laser'], 'sessionRegistrants' => ['eventId', 'weld'], 'completedProgram' => ['programId', 'lathe'], 'goodStanding' => null];
        foreach ($chosen as $set => $record) {
            $this->api->respond('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
            $this->api->respond('POST', self::LISTS, 201, self::list('made', 'Made', 'computed', ['set' => $set, 'record' => null]));
            $fields = ['name' => 'Made', 'description' => '', 'type' => 'computed', 'set' => $set, 'planId' => A::id('plan'), 'roleId' => A::id('role'), 'certificationId' => A::id('laser'), 'eventId' => A::id('weld'), 'programId' => A::id('lathe'), IdempotencyKeys::FIELD => self::KEY];

            $this->post('/admin/mailing-lists', $fields)->assertRedirect('/admin/mailing-lists/'.A::id('made'));

            $peopleSet = $record === null ? ['set' => $set] : ['set' => $set, 'recordId' => A::id($record[1])];
            $this->assertSame(['name' => 'Made', 'type' => 'computed', 'peopleSet' => $peopleSet], array_slice($this->api->callsTo('POST', self::LISTS), -1)[0]['body'], $set);
        }
        $this->assertNull(session('admin.done'));
        $this->assertSame(self::KEY, $this->api->callsTo('POST', self::LISTS)[0]['headers']['Idempotency-Key']);
    }

    public function test_a_subscribed_list_open_to_the_public_is_made_with_no_set(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->api->respond('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('POST', self::LISTS, 201, self::list('news', 'Newsletter', 'subscribed', openToPublic: true));

        $this->post('/admin/mailing-lists', ['name' => 'Newsletter', 'description' => 'News once a month.', 'type' => 'subscribed', 'set' => 'onPlan', 'openToPublic' => '1', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect('/admin/mailing-lists/'.A::id('news'));

        $this->assertSame(['name' => 'Newsletter', 'type' => 'subscribed', 'description' => 'News once a month.', 'openToPublic' => true], $this->api->callsTo('POST', self::LISTS)[0]['body']);
    }

    public function test_a_set_that_names_a_record_with_none_chosen_is_not_sent(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices();

        $this->assertBackWithRefusal($this->post('/admin/mailing-lists', ['name' => 'Laser people', 'type' => 'computed', 'set' => 'certificationHolders', 'certificationId' => '', IdempotencyKeys::FIELD => self::KEY]),
            '/admin/mailing-lists/new', 'Choose the certification.', 'mailingList-certificationId');
        $this->assertSame([], $this->api->callsTo('POST', self::LISTS));
    }

    public function test_a_read_the_form_needs_that_is_refused_draws_its_field_disabled(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices(rolesRefused: true);

        $form = (string) $this->get('/admin/mailing-lists/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<select class="form-select" id="mailingList-roleId" name="roleId"[^>]*disabled#', $form);
        $this->assertStringContainsString('You can&#039;t see roles.', $form);
        $this->assertStringContainsString('name="planId"', $form);
    }

    public function test_a_refusal_goes_back_to_the_new_page_in_the_apis_words_with_what_was_typed_and_an_unsure_one_keeps_its_key(): void
    {
        $this->signInHolding(['messages.mailingList.create', 'messages.mailingList.edit']);
        $this->scriptChoices();
        $this->api->respond('POST', self::LISTS, 422, A::refusal('unknownReference', 'That certification is not on record.', ['peopleSet.recordId' => 'Not on record.']));
        $this->api->respond('POST', self::LISTS, 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));
        $fields = ['name' => 'Laser people', 'type' => 'computed', 'set' => 'certificationHolders', 'certificationId' => A::id('gone'), IdempotencyKeys::FIELD => self::KEY];

        $this->assertBackWithRefusal($this->post('/admin/mailing-lists', $fields), '/admin/mailing-lists/new', 'That certification is not on record.');
        $this->post('/admin/mailing-lists', $fields)->assertRedirect('/admin/mailing-lists/new');

        $again = $this->get('/admin/mailing-lists/new')->assertOk();
        $again->assertSee('value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.')->assertSee('value="Laser people"', false);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part((string) $again->getContent(), 'mailingListNewHead'));
    }

    public function test_the_page_is_its_form_under_the_head_with_its_recipients_after_it_paged_in_place_and_delete_in_more(): void
    {
        $this->signInHolding([...self::ALL, 'members.person.view']);
        $id = A::id('laser');
        $this->api->respond('GET', self::LISTS.'/'.$id, 200, self::list('laser', 'Laser people', 'computed', ['set' => 'certificationHolders', 'record' => ['id' => A::id('cert'), 'etag' => '"rf6572dd0ba4f5d5ce8a9256f2c6cb8d2"', 'name' => 'Laser engraver']], size: 2, description: 'Who may use the laser.'));
        $this->api->respond('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('GET', self::LISTS.'/'.$id.'/members', 200, A::list([
            ['etag' => '"r44a22a7b84c472ab6783e988601a0bcd"', 'address' => 'alex@example.org', 'person' => A::personSummary('alex', 'Alex Sample')],
            ['etag' => '"rf51d0d682f40ef7f684d74de56ef9c6f"', 'address' => 'sub@example.org', 'person' => null],
        ], 'nextAddress'));
        $this->api->respond('GET', self::LISTS.'/'.$id, 200, self::list('laser', 'Laser people', 'computed', ['set' => 'certificationHolders', 'record' => null]));
        $this->api->respond('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('GET', self::LISTS.'/'.$id.'/members', 200, A::list([]));

        $page = $this->get('/admin/mailing-lists/'.$id.'?cursor=here&'.ListUrl::FIELD.'='.rawurlencode('/admin/people'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, 'mailingListHead');
        $this->assertMatchesRegularExpression('#Laser people.*data-testid="mailingListStatus">In use<#s', $head);
        $this->assertMatchesRegularExpression('#href="\#mailingListSection"[^>]*>Mailing list<.*href="\#recipientsSection"[^>]*>Recipients<#s', $head, 'The head links to both sections.');
        $this->assertStringContainsString('form="mailingListForm"', $head);
        $this->assertStringContainsString('Delete Laser people?', $head, 'Delete is in More.');
        $this->assertStringContainsString('Nothing more is sent to it. It stays in the list as retired.', $head);
        $this->assertStringNotContainsString('Take over', $head);
        $this->assertStringNotContainsString('editMailingList', $html, 'The fields are open: there is no Edit.');
        $form = InPlace::part($html, 'mailingListDetails');
        $this->assertMatchesRegularExpression('#<form id="mailingListForm"[^>]*action="http://localhost/admin/mailing-lists/'.$id.'\?'.preg_quote(ListUrl::FIELD.'='.rawurlencode('/admin/people'), '#').'"[^>]*data-mh-target="'.ShowMailingList::PARTS.'"#', $form);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH">', $form);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $form);
        $this->assertStringContainsString('value="Laser people"', $form);
        $this->assertMatchesRegularExpression('#name="description"[^>]*>Who may use the laser\.</textarea>#', $form);
        $this->assertStringNotContainsString('name="openToPublic"', $form, 'A computed list asks nobody to join.');
        $this->assertStringNotContainsString('name="type"', $form, 'The type is fixed once the list is made.');
        $this->assertMatchesRegularExpression('#Type</dt>\s*<dd[^>]*>Computed</dd>\s*<dt class="col-5">People</dt>\s*<dd[^>]*>The holders of one certification: Laser engraver</dd>#', $form);
        $this->assertStringContainsString('The type and the people are fixed once the list is made.', $form);
        $this->assertSame(1, substr_count($html, 'In use'), 'Its status is drawn once, in the head.');
        $page->assertSeeInOrder(['Recipients', 'Everyone on the list now', '2 recipients', 'Email address', 'Person', 'alex@example.org', 'Alex Sample', 'sub@example.org', '—']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('alex').'"', false);
        $this->assertStringNotContainsString('data-mh-read-again', $html);
        $this->assertSame('here', $this->api->callsTo('GET', self::LISTS.'/'.$id.'/members')[0]['query']['cursor'] ?? null);
        $recipients = InPlace::part($html, ShowMailingList::RECIPIENTS);
        $this->assertStringContainsString('?'.ListUrl::FIELD.'='.rawurlencode('/admin/people').'&amp;cursor=nextAddress" rel="next" data-testid="nextPage" data-mh-target="mailingListRecipients"', $recipients, 'The recipients\' pages keep where the page was opened from.');

        $this->get('/admin/mailing-lists/'.$id)->assertSee('The holders of one certification: the record is no longer on record');
    }

    public function test_save_sends_the_name_the_description_and_the_tick_with_the_version_tag_and_redraws_the_page_in_place_keeping_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::ALL);
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $page = url('/admin/mailing-lists/'.A::id('news')).'?'.$kept;
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', openToPublic: true, description: 'News.'));
        $this->api->respond('PATCH', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'The newsletter', 'subscribed'));
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'The newsletter', 'subscribed'));
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news').'/members', 200, A::list([]));
        $this->scriptNeighbors('news');

        $this->call('PATCH', '/admin/mailing-lists/'.A::id('news').'?'.$kept, ['etag' => self::TAG, 'drawn' => '[]', 'name' => 'The newsletter', 'description' => 'News.'], [], [], InPlace::pressed(ShowMailingList::PARTS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $done = session(AdminFeedback::DONE);
        $parts = InPlace::parts((string) $this->get($page, InPlace::read(ShowMailingList::PARTS))->assertOk()->getContent(), ShowMailingList::PARTS);

        $call = $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'))[0];
        $this->assertSame(['name' => 'The newsletter', 'description' => 'News.', 'openToPublic' => false], $call['body'], 'What the old form sent: the box left unticked closes the list.');
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertSame('Mailing list saved', $done);
        $this->assertStringContainsString('The newsletter', $parts['mailingListHead']);
        $this->assertStringContainsString('value="The newsletter"', $parts['mailingListDetails']);
    }

    public function test_a_form_sent_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::ALL);
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', openToPublic: true, description: "Line one.\nLine two."));
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news').'/members', 200, A::list([]));
        $this->scriptNeighbors('news');
        $fields = self::fieldsOf((string) $this->get('/admin/mailing-lists/'.A::id('news').'?'.$kept)->assertOk()->getContent());
        $this->api->respond('PATCH', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));

        $this->patch('/admin/mailing-lists/'.A::id('news').'?'.$kept, $fields)->assertRedirect(url('/admin/mailing-lists/'.A::id('news')).'?'.$kept)->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->patch('/admin/mailing-lists/'.A::id('news').'?'.$kept, array_diff_key($fields, ['openToPublic' => true]));

        $calls = $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'));
        $this->assertCount(1, $calls, 'A form sent as drawn sends nothing; a changed one is sent once.');
        $this->assertSame(['name' => 'Newsletter', 'description' => "Line one.\r\nLine two.", 'openToPublic' => false], $calls[0]['body']);
    }

    public function test_a_refusal_of_the_save_one_made_since_by_someone_else_among_them_is_drawn_in_the_form_with_what_was_typed(): void
    {
        $this->signInHolding(self::ALL);
        $page = url('/admin/mailing-lists/'.A::id('news'));
        $drawn = '"r0000000000000000000000000000a5a5"';
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $this->api->respond('PATCH', self::LISTS.'/'.A::id('news'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, ['etag' => '"r0000000000000000000000000000beef"'] + self::list('news', 'News and notes', 'subscribed'));
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news').'/members', 200, A::list([]));

        $this->call('PATCH', '/admin/mailing-lists/'.A::id('news'), ['etag' => $drawn, 'drawn' => '[]', 'name' => 'The newsletter'], [], [], InPlace::pressed(ShowMailingList::PARTS, $page))->assertRedirect($page);
        $again = $this->get($page)->assertOk();

        $this->assertSame($drawn, $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'))[0]['headers']['If-Match'] ?? null);
        $again->assertSeeInOrder(['News and notes', 'data-testid="mailingListRefused"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $again->assertSee('value="The newsletter"', false)->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part((string) $again->getContent(), 'mailingListHead'));
    }

    public function test_the_page_opened_from_the_list_steps_through_it_and_a_way_back_that_is_not_a_page_of_the_admin_screens_is_not_followed(): void
    {
        $this->signInHolding(self::ALL);
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news').'/members', 200, A::list([]));
        $this->api->respond('GET', self::LISTS.'/'.A::id('news').'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('first'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'First list'],
            'next' => ['id' => A::id('third'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Third list'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);

        $html = (string) $this->get('/admin/mailing-lists/'.A::id('news').'?'.$kept)->assertOk()->getContent();
        $untrusted = (string) $this->get('/admin/mailing-lists/'.A::id('news').'?'.ListUrl::FIELD.'='.rawurlencode('https://elsewhere.example/admin/mailingLists'))->assertOk()->getContent();

        $head = InPlace::part($html, 'mailingListHead');
        $this->assertStringContainsString('href="'.e(self::FROM).'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/mailing-lists/'.A::id('first')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/mailing-lists/'.A::id('third')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS.'/'.A::id('news').'/neighbors')[0]['query'], 'The list takes no filter.');
        $this->assertStringContainsString('href="http://localhost/admin/mailing-lists/'.A::id('news').'?'.$kept.'"', $head, 'Discard keeps the list.');
        $this->assertStringContainsString('action="http://localhost/admin/mailing-lists/'.A::id('news').'/retire?'.$kept.'"', $head, 'Delete keeps the list.');
        $this->assertCount(1, $this->api->callsTo('GET', self::LISTS.'/'.A::id('news').'/neighbors'), 'A way back that is no list is not stepped through.');
        $this->assertStringContainsString('href="http://localhost/admin/mailing-lists" title="Back to Mailing lists" data-testid="back"', InPlace::part($untrusted, 'mailingListHead'), 'Back leads to Mailing lists.');
        $this->assertStringNotContainsString('elsewhere.example" title', $untrusted);
    }

    public function test_a_list_in_the_imports_charge_has_no_save_and_is_taken_over_in_place_once_confirmed_keeping_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::ALL);
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $page = url('/admin/mailing-lists/'.A::id('imported')).'?'.$kept;
        $this->api->respond('GET', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported announcements', 'subscribed', inCharge: 'source'));
        $this->api->respond('PATCH', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported announcements', 'subscribed'));
        $this->api->respond('GET', self::LISTS.'/'.A::id('imported'), 200, self::list('imported', 'Imported announcements', 'subscribed'));
        $this->api->fallback('GET', self::LISTS.'/'.A::id('imported').'/members', 200, A::list([]));
        $this->scriptNeighbors('imported');

        $shown = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/mailing-lists/'.A::id('imported').'/take-over?'.$kept, ['etag' => self::TAG], [], [], InPlace::pressed(ShowMailingList::PARTS, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowMailingList::PARTS))->getContent();

        $head = InPlace::part($shown, 'mailingListHead');
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A list the import keeps has no Save.');
        $this->assertStringContainsString('<fieldset disabled data-testid="mailingListFields">', $shown);
        $this->assertStringContainsString('The import keeps this list. Nothing is sent to it until it is taken over.', InPlace::part($shown, 'mailingListDetails'));
        $this->assertStringContainsString('Take over Imported announcements from the import?', $head);
        $this->assertStringContainsString('From then on the list is kept here, and the import no longer changes it.', $head);
        $this->assertStringContainsString('data-mh-target="mailingListHead mailingListDetails"', $head);
        $this->assertStringNotContainsString('retireMailingList', $head);
        $this->assertSame(['inCharge' => 'system'], $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('imported'))[0]['body']);
        $this->assertSame(self::TAG, $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('imported'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringNotContainsString('The import keeps this list.', InPlace::part($html, 'mailingListDetails'));
        $this->assertStringContainsString('In use', InPlace::part($html, 'mailingListHead'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_delete_retires_the_list_in_place_once_confirmed_keeping_where_it_was_opened_from_and_a_refusal_is_said_in_the_apis_words(): void
    {
        $this->signInHolding(self::ALL);
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $page = url('/admin/mailing-lists/'.A::id('news')).'?'.$kept;
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed'));
        $this->api->respond('PATCH', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', retiredAt: A::MOMENT));
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', retiredAt: A::MOMENT));
        $this->api->respond('PATCH', self::LISTS.'/'.A::id('news'), 422, A::refusal('inChargeElsewhere', 'The import keeps this list. Take it over before you change it.'));
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', retiredAt: A::MOMENT));
        $this->api->fallback('GET', self::LISTS.'/'.A::id('news').'/members', 200, A::list([]));
        $this->scriptNeighbors('news');

        $shown = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/mailing-lists/'.A::id('news').'/retire?'.$kept, ['etag' => self::TAG], [], [], InPlace::pressed(ShowMailingList::PARTS, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowMailingList::PARTS))->getContent();
        $refused = $this->call('POST', '/admin/mailing-lists/'.A::id('news').'/retire?'.$kept, ['etag' => self::TAG], [], [], ['HTTP_REFERER' => $page]);

        $this->assertStringContainsString('Delete Newsletter?', $shown);
        $this->assertStringContainsString('data-mh-target="'.ShowMailingList::PARTS.'"', InPlace::part($shown, 'mailingListHead'), 'Delete names the part that holds the form, so the page asks first.');
        $this->assertSame(['retired' => true], $this->api->callsTo('PATCH', self::LISTS.'/'.A::id('news'))[0]['body']);
        $this->assertMatchesRegularExpression('#data-testid="mailingListRetired">Retired <time[^>]*>15 Jan 2030, 09:30 UTC</time>\s*\. Nothing more is sent to it\.#', InPlace::part($html, 'mailingListDetails'));
        $head = InPlace::part($html, 'mailingListHead');
        $this->assertStringNotContainsString('retireMailingList', $head, 'A retired list has no More.');
        $this->assertStringNotContainsString('data-testid="save"', $head, 'and no Save.');
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $refused->assertRedirect($page);
        $this->get($page)->assertSee('The import keeps this list. Take it over before you change it.');
    }

    public function test_a_person_who_may_not_see_who_is_on_a_list_is_told_so(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->respond('GET', self::LISTS.'/'.A::id('news'), 200, self::list('news', 'Newsletter', 'subscribed', openToPublic: true));

        $page = $this->get('/admin/mailing-lists/'.A::id('news'))->assertOk();

        $page->assertSee('name="openToPublic" value="1" checked', false);
        $page->assertSeeInOrder(['Open to the public', 'Recipients', 'You can\'t see who is on this list.'])->assertDontSee('Email address');
        $this->assertSame([], $this->api->callsTo('GET', self::LISTS.'/'.A::id('news').'/members'));
    }

    /**
     * Script a list's place in the list of mailing lists, for every read: the only list.
     *
     * @param  string  $word  The word the list's id is made from.
     */
    private function scriptNeighbors(string $word): void
    {
        $this->api->fallback('GET', self::LISTS.'/'.A::id($word).'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
    }

    /**
     * What the page's form sends as it is drawn, as a browser sends it: each field that is not disabled, a box
     * only where it is ticked, and a text area's line breaks as two characters.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="mailingListForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || in_array($field->getAttribute('name'), ['_method', '_token'], true) || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null
                || $type === 'submit' || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => str_replace("\n", "\r\n", (string) $field->textContent),
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * Script the reads the new form makes, for every call: the sets, the plans, the roles, the certifications,
     * the sessions and the programs, with the roles refused where asked.
     *
     * @param  bool  $rolesRefused  Whether the roles' read is refused for want of the permission.
     */
    private function scriptChoices(bool $rolesRefused = false): void
    {
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([
            ['id' => A::id('plan'), 'etag' => '"r200d14e7b8ad87f311041d4abbc1fe26"', 'name' => 'Monthly plan', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
                'gracePeriodSeconds' => 1209600, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []],
        ]));
        if ($rolesRefused) {
            $this->api->fallback('GET', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You do not have permission to do that.', [], 'system.role.view'));
        } else {
            $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('role', 'Front desk')]));
        }
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver'), self::certification('saw', 'Old saw', A::MOMENT)]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([CalendarAnswers::session('weld', 'Intro to welding', new \DateTimeImmutable('2030-01-20T18:00:00Z'))]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program('lathe', 'Lathe basics'), self::program('forge', 'Old forge', A::MOMENT)]));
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
            ['etag' => '"r0cc2c53c1fdbeb0627ab7e3601f1496d"', 'set' => 'sessionRegistrants', 'recordType' => 'event', 'words' => 'the people registered for one session'],
            ['etag' => '"r72e92c21999a5e94cff67f56eebb4f11"', 'set' => 'instructors', 'recordType' => null, 'words' => 'instructors'],
            ['etag' => '"r8e97dce46953048dc43ebeb15e9e8347"', 'set' => 'completedProgram', 'recordType' => 'program', 'words' => 'the people who completed one program'],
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
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'removesFromProgramChannel' => false, 'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A program as listPrograms answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was retired; null while it is offered.
     * @return array<string, mixed>
     */
    private static function program(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"raa20a4fd88512d404a622f9eba6368d4"', 'name' => $name, 'description' => '', 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'categories' => [], 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [], 'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false, ...($retiredAt === null ? [] : ['retiredAt' => $retiredAt]), 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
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
