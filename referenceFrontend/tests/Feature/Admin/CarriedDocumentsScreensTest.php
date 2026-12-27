<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Controllers\Admin\Documents\DocumentWords;
use App\Http\Controllers\Admin\Programs\ProgramInput;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers;
use Tests\Support\ProgramAnswers;

/**
 * The documents a program and a certification carry, on the admin's screens, with the client faked: the card Documents
 * of each one's page, the group Documents of each one's Edit sending its ticks in the one change only where they
 * changed, a steward's document page opened only where the document says they may change it, and the audience of the
 * people registered for a class of its program (CNT-7, CNT-1, PRM-5).
 */
final class CarriedDocumentsScreensTest extends AdminScreenTestCase
{
    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The version tag of the document as the API answers it. */
    private const string TAG = '"rfc7b2ede966456b3d0dbb0385a735411"';

    /** What a person who manages programs holds. */
    private const array PROGRAMS = ['events.program.view', 'events.program.create', 'events.program.delete', 'events.program.edit', 'events.programInstructor.create', 'events.programInstructor.delete'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page reads the three lists Who can read it is chosen from, where it is drawn to choose from: empty here unless a test says.
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        // A document's page reads what carries it, each list kept to the document: nothing here unless a test says.
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('saw').'/versions', 200, A::list([]));
        // The program's page is its form, and under it lists its instructors: none here.
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program').'/instructors', 200, A::list([]));
    }

    /** The part of a certification's page that lists its documents. */
    private const string CERTIFICATION_PART = 'certificationFields';

    /** What an area's steward holds: no permission over documents at all. */
    private const array STEWARD = ['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create'];

    public function test_a_programs_documents_are_ticked_on_its_page_which_is_its_form_and_the_old_form_is_gone(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->scriptProgram([self::summary('handout', 'Sample handout', false), self::summary('rules', 'Sample rules', true)]);

        $card = InPlace::part((string) $this->get($this->programPage())->assertOk()->getContent(), 'programBody');

        $card = substr($card, (int) strpos($card, 'data-testid="programDocuments"'));
        $this->assertStringContainsString('Documents', $card);
        $this->assertStringContainsString('data-testid="carriedDocumentsField"', $card, 'The documents are a group of the program\'s form.');
        $this->assertStringNotContainsString('Choose documents', $card);
        $this->get($this->programPage().'/documents')->assertNotFound();
        $this->put($this->programPage().'/documents', ['documentIds' => [A::id('handout')]])->assertStatus(405);
    }

    public function test_the_programs_edit_draws_every_document_it_carries_in_one_group_in_order_marking_what_must_be_signed_and_the_rest_by_title_leaving_out_deleted_ones(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['documents' => [self::summary('rules', 'Zebra rules', true), self::summary('handout', 'Handout', false)]]));
        $signing = ['signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false]];
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([
            self::heading('alpha', 'Alpha notes'), self::heading('handout', 'Handout'), self::heading('gone', 'Gone sheet', ['retiredAt' => A::MOMENT]),
            self::heading('beta', 'Beta notes', $signing), self::heading('rules', 'Zebra rules', $signing),
        ]));

        $form = $this->get($this->programPage());

        self::assertAdminPage($form);
        $html = (string) $form->getContent();
        $group = substr($html, (int) strpos($html, 'data-testid="carriedDocumentsField"'));
        $group = substr($group, 0, (int) strpos($group, '</fieldset>'));
        $this->assertStringContainsString('<legend class="form-label">Documents</legend>', $group);
        $this->assertStringContainsString('Documents people get with it, such as a handout or an agreement of its own. They are shown in this order, up to 20. One that must be signed is signed before the class, after what the building asks of everyone.', $group);
        $this->assertStringNotContainsString('Gone sheet', $group);
        $this->assertSame(2, substr_count($group, 'checked'));
        $this->assertMatchesRegularExpression('#value="'.A::id('rules').'" checked>\s*<span class="form-check-label">Zebra rules <span[^>]*data-testid="mustBeSigned"[^>]*>Must be signed</span>.*value="'.A::id('handout').'" checked>.*value="'.A::id('alpha').'"\s*>.*value="'.A::id('beta').'"\s*>\s*<span class="form-check-label">Beta notes <span[^>]*>Must be signed#s', $group, 'The agreement it carries first, in its order, marked; what it does not carry by title.');
        $this->assertSame(2, substr_count($group, 'data-testid="mustBeSigned"'));
        $this->assertMatchesRegularExpression('#name="documentPositions\['.A::id('rules').'\]" value="1".*name="documentPositions\['.A::id('handout').'\]" value="2".*name="documentPositions\['.A::id('alpha').'\]" value=""#s', $group);
        $this->assertStringContainsString('name="documentIdsCarried" value="'.A::id('rules').' '.A::id('handout').'"', $group, 'What it carries, in its order.');
        $this->assertStringNotContainsString('data-testid="programAgreements"', $html, 'No line of its own for its agreements.');
        $this->assertLessThan(strpos($html, 'data-testid="carriedDocumentsField"'), (int) strpos($html, 'id="programDocumentsTitle"'), 'Documents stand in the card Documents.');
        $this->assertStringContainsString('src="/assets/orderRows.js?v=', $html);
        $this->assertStringContainsString('action="'.url($this->programPage()).'"', $html);
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/documents')[0]['query']);
    }

    public function test_the_programs_documents_leave_out_one_required_for_anything_unless_the_program_carries_it(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['documents' => [self::summary('safety', 'Safety agreement', true)]]));
        $signing = static fn (array $requiredFor): array => ['signing' => ['requiredFor' => $requiredFor, 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false]];
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([
            self::heading('safety', 'Safety agreement', $signing(['events', 'access'])), self::heading('joining', 'Membership agreement', $signing(['membership'])),
            self::heading('consent', 'Laser consent', $signing([])),
        ]));

        $html = (string) $this->get($this->programPage())->assertOk()->getContent();
        $group = substr($html, (int) strpos($html, 'data-testid="carriedDocumentsField"'));
        $group = substr($group, 0, (int) strpos($group, '</fieldset>'));

        $this->assertMatchesRegularExpression('#value="'.A::id('safety').'" checked>#', $group, 'One it carries is drawn whatever it is required for.');
        $this->assertStringNotContainsString('Membership agreement', $group, 'One required for anything is asked by that, not by the program.');
        $this->assertStringContainsString('Laser consent', $group);
    }

    public function test_the_programs_store_items_are_pills_in_order_added_from_a_search_of_the_store_and_sent_in_order(): void
    {
        $this->signInHolding([...self::PROGRAMS, 'members.item.create', 'members.item.edit']);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['itemIds' => [A::id('kit'), A::id('blades')]]));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([ItemAnswers::item('blades', 'Spare blades', ['shownInStore' => false]), ItemAnswers::item('kit', 'Starter kit'), ItemAnswers::item('gloves', 'Gloves')]));

        $html = (string) $this->get($this->programPage())->assertOk()->getContent();
        $at = (int) strpos($html, 'data-testid="listedItems"');
        $line = substr($html, $at, (int) strpos($html, '</fieldset>', $at) - $at);

        $this->assertStringContainsString('<legend class="form-label">Store items</legend>', $line);
        $this->assertMatchesRegularExpression('#name="itemIds\[\]" value="'.A::id('kit').'".*data-mh-pill-name>Starter kit</span>.*name="itemIds\[\]" value="'.A::id('blades').'".*data-mh-pill-name>Spare blades \(not shown in the Store\)</span>#s', $line, 'The program\'s order.');
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/store-items"', $line);
        $this->assertStringContainsString('>+ Add a store item</button>', $line);
        $this->assertStringContainsString('name="itemIdsListed" value="'.A::id('kit').' '.A::id('blades').'"', $line);

        $found = (string) $this->get('/admin/picks/store-items?search=s')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-name="Gloves".*data-name="Spare blades \(not shown in the Store\)".*data-name="Starter kit"#s', $found, 'Every item, by name.');

        $this->api->respond('PATCH', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program'));
        $this->patch($this->programPage(), [...self::programForm(), 'itemIdsDrawn' => '1', 'itemIdsListed' => A::id('kit').' '.A::id('blades'),
            'itemIds' => [A::id('blades'), A::id('gloves')]])->assertRedirect($this->programPage());
        $this->assertSame([['itemIds' => [A::id('blades'), A::id('gloves')]]], array_column($this->api->callsTo('PATCH', '/api/v1/programs/'.A::id('program')), 'body'));
    }

    public function test_a_new_program_follows_the_setting_of_reviews_and_its_documents_and_store_items_and_create_sends_them(): void
    {
        $this->signInHolding([...self::PROGRAMS, 'members.item.create', 'members.item.edit']);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('alpha', 'Alpha notes'), self::heading('handout', 'Handout')]));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([ItemAnswers::item('kit', 'Starter kit')]));

        $html = (string) $this->get('/admin/programs/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#name="reviewsFollowOrganizationSettings" value="1"\s+checked#', $html, 'A new program follows the setting of reviews to start with.');
        $card = substr($html, (int) strpos($html, 'data-testid="programDocuments"'));
        $this->assertStringContainsString('data-testid="carriedDocumentsField"', $card);
        $this->assertStringContainsString('name="documentIdsCarried" value=""', $card, 'It carries none yet.');
        $this->assertStringContainsString('name="itemIdsListed" value=""', $card, 'It lists none yet.');
        $this->assertStringContainsString('>Handout<', $card);

        $this->api->respond('POST', '/api/v1/programs', 201, ProgramAnswers::program('made'));
        $this->post('/admin/programs', ['name' => 'Safety class one', 'type' => 'class', 'currency' => 'USD', 'reviewsFollowOrganizationSettings' => '0', ProgramInput::SESSION_REVIEWS => '0', 'idempotencyKey' => str_repeat('k', 20),
            'documentIdsDrawn' => '1', 'documentIdsCarried' => '', 'documentIds' => [A::id('alpha'), A::id('handout')], 'documentPositions' => [A::id('handout') => '1', A::id('alpha') => '2'],
            'itemIdsDrawn' => '1', 'itemIdsListed' => '', 'itemIds' => [A::id('kit')]])->assertRedirect('http://localhost/admin/programs/'.A::id('made'));

        $this->assertSame([['name' => 'Safety class one', 'type' => 'class', 'documentIds' => [A::id('handout'), A::id('alpha')], 'reviewsAsked' => false, 'itemIds' => [A::id('kit')]]],
            array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body'), 'The review tick, the documents in their order and the items, in the one create.');
    }

    public function test_the_programs_store_items_are_drawn_disabled_for_one_who_may_not_read_every_item(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['itemIds' => [A::id('kit')]]));
        $html = (string) $this->get($this->programPage())->assertOk()->getContent();
        $at = (int) strpos($html, 'data-testid="listedItems"');
        $line = substr($html, $at, (int) strpos($html, '</fieldset>', $at) - $at);
        $this->assertMatchesRegularExpression('#disabled[^>]*data-testid="listedItemsAdd"|data-testid="listedItemsAdd"[^>]*disabled#', $line);
        $this->assertStringContainsString(NoPermission::WORDS, $line);
        $this->assertStringNotContainsString('name="itemIdsDrawn"', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items'));
    }

    public function test_the_programs_save_sends_its_documents_in_the_one_change_only_where_their_ticks_or_order_changed(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->respond('PATCH', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program'));
        $this->api->respond('PATCH', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program'));
        $carried = ['documentIdsDrawn' => '1', 'documentIdsCarried' => A::id('rules').' '.A::id('handout')];

        $this->patch($this->programPage(), [...self::programForm(['name' => 'Typed again']), ...$carried,
            'documentIds' => [A::id('rules'), A::id('handout')], 'documentPositions' => [A::id('rules') => '1', A::id('handout') => '2']])->assertRedirect($this->programPage());
        $this->patch($this->programPage(), [...self::programForm(), ...$carried,
            'documentIds' => [A::id('rules'), A::id('handout')], 'documentPositions' => [A::id('rules') => '2', A::id('handout') => '1']])->assertRedirect($this->programPage());
        $this->patch($this->programPage(), [...self::programForm(), ...$carried,
            'documentIds' => [A::id('rules'), A::id('handout')], 'documentPositions' => [A::id('rules') => '1', A::id('handout') => '2']])->assertRedirect($this->programPage());

        $sent = $this->api->callsTo('PATCH', '/api/v1/programs/'.A::id('program'));
        $this->assertSame([['name' => 'Typed again'], ['documentIds' => [A::id('handout'), A::id('rules')]]], array_column($sent, 'body'), 'Documents left as drawn are not sent, and a form with nothing changed calls nothing.');
        $this->assertSame(ProgramAnswers::ETAG, $sent[1]['headers']['If-Match'] ?? null);
    }

    public function test_the_programs_save_sends_the_documents_in_the_order_of_their_positions_a_missing_or_bad_one_last_and_equal_ones_as_drawn(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->respond('PATCH', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program'));

        $this->patch($this->programPage(), [...self::programForm(), 'documentIdsDrawn' => '1', 'documentIdsCarried' => '',
            'documentIds' => [A::id('alpha'), A::id('beta'), A::id('gamma'), A::id('delta'), A::id('omega')],
            'documentPositions' => [A::id('alpha') => '', A::id('beta') => '3', A::id('gamma') => 'two', A::id('delta') => '1', A::id('omega') => '3', A::id('unticked') => '1'],
        ])->assertRedirect($this->programPage());

        $this->assertSame([['documentIds' => [A::id('delta'), A::id('beta'), A::id('omega'), A::id('alpha'), A::id('gamma')]]], array_column($this->api->callsTo('PATCH', '/api/v1/programs/'.A::id('program')), 'body'));
    }

    public function test_a_refused_choice_draws_the_edit_again_with_the_ticks_and_positions_sent_and_the_servers_words_beside_the_document(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->respond('PATCH', '/api/v1/programs/'.A::id('program'), 422, A::refusal('unknownReference', 'One of those documents is not there.', ['documentIds.0' => 'There is no such document.']));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program'));
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::heading('alpha', 'Alpha notes'), self::heading('beta', 'Beta notes'), self::heading('gamma', 'Gamma notes')]));

        $this->from(url($this->programPage()))->patch($this->programPage(), [...self::programForm(), 'documentIdsDrawn' => '1', 'documentIdsCarried' => '',
            'documentIds' => [A::id('alpha'), A::id('beta')], 'documentPositions' => [A::id('alpha') => '7', A::id('beta') => '2', A::id('gamma') => ''],
        ])->assertRedirect($this->programPage());
        $html = (string) $this->get($this->programPage())->assertOk()->getContent();

        $this->assertSame([['documentIds' => [A::id('beta'), A::id('alpha')]]], array_column($this->api->callsTo('PATCH', '/api/v1/programs/'.A::id('program')), 'body'));
        $this->assertStringContainsString('One of those documents is not there.', $html);
        $this->assertMatchesRegularExpression('#value="'.A::id('beta').'" checked>\s*<span class="form-check-label">Beta notes</span>\s*<span class="invalid-feedback d-block">There is no such document\.</span>'
            .'.*name="documentPositions\['.A::id('beta').'\]" value="2".*value="'.A::id('alpha').'" checked>.*name="documentPositions\['.A::id('alpha').'\]" value="7"'
            .'.*value="'.A::id('gamma').'"\s*>.*name="documentPositions\['.A::id('gamma').'\]" value=""#s', $html);
    }

    public function test_after_a_refusal_the_frontend_made_the_programs_edit_goes_back_with_the_tag_and_the_documents_it_was_first_drawn_with(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['etag' => '"r9999999999999999999999999999dddd"',
            'documents' => [self::summary('rules', 'Shop rules', true), self::summary('handout', 'Handout', false)]]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Shop rules'), self::heading('handout', 'Handout')]));
        $first = ['documentIdsDrawn' => '1', 'documentIdsCarried' => A::id('rules'), 'documentIds' => [A::id('rules')], 'documentPositions' => [A::id('rules') => '1']];

        $this->from(url($this->programPage()))->patch($this->programPage(), [...self::programForm(['pricingLevels' => [['memberPrice' => 'abc']]]), ...$first])->assertRedirect($this->programPage());
        $html = (string) $this->get($this->programPage())->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/programs/'.A::id('program')), 'The frontend refuses the price before sending anything.');
        $this->assertStringContainsString('name="etag" value="'.e(ProgramAnswers::ETAG).'"', $html, 'The form drawn again carries the tag it was sent with.');
        $this->assertStringContainsString('name="documentIdsCarried" value="'.A::id('rules').'"', $html, 'And the documents as they were first drawn.');
    }

    public function test_a_certifications_card_lists_its_documents_offers_new_document_and_no_other_press_and_the_old_form_is_gone(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->respond('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification(['documents' => [self::summary('procedure', 'Track saw procedure', false)]]));

        $html = (string) $this->get($this->certificationPage())->assertOk()->getContent();
        $card = InPlace::part($html, self::CERTIFICATION_PART);

        $this->assertMatchesRegularExpression('#href="'.preg_quote(url('/admin/documents/'.A::id('procedure')), '#').'"[^>]*>Open</a>#', $card, 'Each document carried opens its page.');
        $this->assertStringContainsString('href="'.url($this->certificationPage().'/documents/new').'" data-mh-page="" data-testid="newCertificationDocument">New document</a>', $card, 'New document opens the page that writes it, never a modal.');
        $this->assertStringNotContainsString('Choose documents', $card);
        $this->assertStringContainsString('data-mh-target="'.ShowCertification::DETAILS.'"', $html, 'The page\'s Save redraws the form that holds them.');
        $this->assertStringContainsString('src="/assets/orderRows.js?v=', $html);
        $this->get($this->certificationPage().'/documents')->assertNotFound();
        $this->put($this->certificationPage().'/documents', ['documentIds' => [A::id('procedure')]])->assertStatus(405);
    }

    public function test_new_document_is_drawn_disabled_for_a_person_who_may_not_manage_certifications(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $this->api->respond('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());

        $card = InPlace::part((string) $this->get($this->certificationPage())->assertOk()->getContent(), self::CERTIFICATION_PART);

        InPlace::assertDisabledIn($card, 'newCertificationDocument');
        $this->assertStringContainsString('No documents. Documents people get with this certification, such as a tool\'s procedure, are listed here.', $card);
    }

    public function test_a_certifications_new_document_is_a_page_that_leads_back_to_it_and_asks_no_type_and_no_menu(): void
    {
        $this->signInHolding(self::STEWARD);
        foreach (['/api/v1/plans', '/api/v1/roles', '/api/v1/certifications'] as $list) {
            $this->api->fallback('GET', $list, 200, A::list([]));
        }
        $this->api->respond('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());

        $html = (string) $this->get('/admin/certifications/'.A::id('saw').'/documents/new')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.url('/admin/certifications/'.A::id('saw')).'" title="Back to Track saw" data-testid="back"', $html);
        $this->assertStringContainsString('For Track saw. It is kept as version 1, not in the menu', $html);
        $this->assertStringContainsString('action="'.url('/admin/certifications/'.A::id('saw').'/documents').'"', $html);
        $this->assertStringNotContainsString('name="bodyType"', $html);
        $this->assertStringNotContainsString('name="inMenu"', $html);
        $this->assertStringContainsString('name="audience" value="certificationHolders" required checked', $html);
    }

    public function test_a_certifications_page_draws_its_documents_and_sends_them_in_the_one_change_only_where_they_changed(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->respond('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification(['documents' => [self::summary('procedure', 'Track saw procedure', false), self::summary('handbook', 'Handbook', false)]]));
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::heading('handbook', 'Handbook'), self::heading('procedure', 'Track saw procedure')]));
        $this->api->respond('PATCH', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());
        $this->api->respond('PATCH', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());
        $carried = ['etag' => self::TAG, 'name' => 'Track saw', 'fieldsDrawn' => 'drawn', 'documentIdsDrawn' => '1', 'documentIdsCarried' => A::id('procedure').' '.A::id('handbook')];

        $form = (string) $this->get($this->certificationPage())->assertOk()->getContent();
        $this->patch($this->certificationPage(), [...$carried, 'documentIds' => [A::id('procedure'), A::id('handbook')], 'documentPositions' => [A::id('procedure') => '1', A::id('handbook') => '2']])
            ->assertRedirect($this->certificationPage());
        $this->patch($this->certificationPage(), [...$carried, 'documentIds' => [A::id('procedure'), A::id('handbook')], 'documentPositions' => [A::id('procedure') => '2', A::id('handbook') => '1']])
            ->assertRedirect($this->certificationPage());

        $this->assertMatchesRegularExpression('#data-testid="certificationRequirementsField">.*<legend class="visually-hidden">Requirements</legend>.*<legend class="form-label">Documents</legend>#s', $form);
        $this->assertStringContainsString('such as a tool&#039;s procedure. They are shown in this order, up to 20.', $form);
        $this->assertStringNotContainsString('signed at check-in', $form);
        $this->assertMatchesRegularExpression('#name="documentPositions\['.A::id('procedure').'\]" value="1".*name="documentPositions\['.A::id('handbook').'\]" value="2"#s', $form);
        $this->assertStringContainsString('src="/assets/orderRows.js?v=', $form);
        $sent = array_column($this->api->callsTo('PATCH', '/api/v1/certifications/'.A::id('saw')), 'body');
        $this->assertIsArray($sent[0]);
        $this->assertArrayNotHasKey('documentIds', $sent[0], 'Documents left as drawn are not sent.');
        $this->assertIsArray($sent[1]);
        $this->assertSame([A::id('handbook'), A::id('procedure')], $sent[1]['documentIds']);
    }

    public function test_a_new_certification_asks_its_documents_and_create_sends_them_in_their_order(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('alpha', 'Alpha notes'), self::heading('handout', 'Handout')]));

        $html = (string) $this->get('/admin/certifications/new')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="carriedDocumentsField"', $html);
        $this->assertStringContainsString('name="documentIdsCarried" value=""', $html, 'It carries none yet.');

        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification());
        $this->post('/admin/certifications', ['name' => 'Saw', 'idempotencyKey' => str_repeat('k', 20),
            'documentIdsDrawn' => '1', 'documentIdsCarried' => '', 'documentIds' => [A::id('alpha'), A::id('handout')], 'documentPositions' => [A::id('handout') => '1', A::id('alpha') => '2']])
            ->assertRedirect('http://localhost/admin/certifications/'.A::id('saw'));

        $this->assertSame([A::id('handout'), A::id('alpha')], $this->api->callsTo('POST', '/api/v1/certifications')[0]['body']['documentIds'] ?? null);
    }

    public function test_new_document_starts_for_the_holders_of_the_certification_and_is_sent_with_its_key_and_no_tag_on_to_its_page(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->respond('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification()]));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/certifications/'.A::id('saw').'/documents', 201, self::document(['id' => A::id('made'), 'inMenu' => false]));

        $form = $this->get($this->certificationPage().'/documents/new');
        $made = $this->from(url($this->certificationPage()))->post($this->certificationPage().'/documents', [
            'title' => 'Track saw procedure', 'body' => "Keep the guard on.\n", 'audience' => 'certificationHolders', 'certificationId' => A::id('saw'), IdempotencyKeys::FIELD => self::KEY,
        ]);

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['New document', 'For Track saw. It is kept as version 1, not in the menu', 'Title', 'Text', 'Preview', 'Who can read it']);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#name="audience" value="certificationHolders" required checked[ >]#', $html);
        $this->assertMatchesRegularExpression('#<option value="'.A::id('saw').'" selected>Track saw</option>#', $html);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $html);
        $this->assertStringContainsString('action="'.url($this->certificationPage().'/documents').'"', $html);
        $this->assertStringNotContainsString('data-testid="documentInMenu"', $html);
        $made->assertRedirect('/admin/documents/'.A::id('made'));
        $sent = $this->api->callsTo('POST', '/api/v1/certifications/'.A::id('saw').'/documents');
        $this->assertSame(['title' => 'Track saw procedure', 'body' => "Keep the guard on.\n", 'audience' => ['set' => 'certificationHolders', 'recordId' => A::id('saw')]], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->assertArrayNotHasKey('If-Match', $sent[0]['headers']);
    }

    public function test_a_steward_opens_a_document_the_server_says_they_may_change_and_its_edit_sends_the_tag(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification()]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4]));

        $page = $this->get('/admin/documents/'.A::id('page'));
        $edit = $this->get('/admin/documents/'.A::id('page'));
        $this->from(url('/admin/documents/'.A::id('page')))->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "New text.\n", 'etag' => self::TAG, IdempotencyKeys::FIELD => self::KEY,
            'audience' => 'goodStanding'])->assertRedirect('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        self::assertAdminPage($edit);
        $edit->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertSame(self::TAG, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0]['headers']['If-Match']);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<fieldset class="mb-0"  data-testid="textGroup">', $html, 'The title and the text are open to the steward.');
        $this->assertStringContainsString('<fieldset class="mb-0"  data-testid="audienceGroup">', $html, 'Who can read it is open to the steward.');
        $this->assertStringContainsString('Delete this document?', InPlace::part($html, 'documentHead'), 'A steward of its certification may delete it, as the server says.');
        $this->assertMatchesRegularExpression('#<fieldset class="mb-0" disabled data-testid="menuGroup">\s*<legend class="form-label visually-hidden">Where it is shown</legend>\s*<div class="form-hint mb-2" data-testid="menuNoPermission">'.preg_quote(NoPermission::WORDS, '#').'</div>#',
            $html, 'The menu\'s tick is drawn disabled for a person whose roles do not manage documents.');
        $this->assertStringContainsString('<fieldset class="mb-0" disabled data-testid="signingGroup">', $html, 'Signing is the agreement manager\'s alone.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'The menu\'s tick posted anyway is not read.');
    }

    public function test_a_steward_who_may_delete_its_versions_is_shown_delete_disabled_on_a_signed_one(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification()]));
        $version = static fn (int $number, bool $signed): array => ['etag' => self::TAG, 'documentId' => A::id('page'), 'number' => $number, 'title' => 'Sample shop rules', 'body' => "Read it.\n", 'bodyFormat' => 'markdown',
            'linkUrl' => null, 'pdf' => null, 'files' => [], 'madeByPersonId' => null, 'signAgainBy' => null, 'createdAt' => A::MOMENT, 'signed' => $signed];
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([$version(1, true), $version(2, false), $version(3, false)]));

        $versions = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'versionsList');

        $this->assertMatchesRegularExpression('#disabled="" title="Signed" data-testid="deleteVersion">Delete#', $versions, 'The steward is told version 1 is signed.');
        $this->assertStringContainsString('action="'.url('/admin/documents/'.A::id('page').'/versions/2').'"', $versions);
    }

    public function test_a_steward_is_refused_a_document_the_server_says_they_may_not_change(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        foreach (['', '/files/new'] as $path) {
            $refused = $this->get('/admin/documents/'.A::id('page').$path);

            self::assertAdminPage($refused, 403);
            $refused->assertSee('data-code="permissionMissing"', false)->assertDontSee('Sample shop rules');
        }
        $list = $this->get('/admin/documents');
        self::assertAdminPage($list, 403);
    }

    public function test_a_steward_adds_a_file_to_and_fetches_a_file_of_a_document_the_server_says_they_may_change_and_is_refused_one_it_does_not(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondWithFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), '%PDF-1.4 rules', 'application/pdf', 'rules.pdf');
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        $form = $this->get('/admin/documents/'.A::id('page').'/files/new');
        $file = $this->get('/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'));
        $refused = $this->get('/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'));

        self::assertAdminPage($form);
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $file->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="rules.pdf"');
        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="permissionMissing"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile')), 'A file the server does not let them change is not fetched.');
    }

    public function test_a_steward_whose_roles_powers_have_lapsed_is_asked_for_the_second_factor(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->signInSessionId, self::STEWARD));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $refused = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertDontSee('Sample shop rules');
    }

    public function test_an_agreements_manager_alone_may_delete_an_agreement_and_change_its_menu_where_a_steward_may_not(): void
    {
        $this->signInHolding(['messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => null, 'files' => [], 'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false]]));

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertStringContainsString('Delete this document?', InPlace::part($html, 'documentHead'));
        $this->assertStringNotContainsString(NoPermission::WORDS, InPlace::part($html, 'documentHead'));
        $this->assertStringContainsString('<fieldset class="mb-0"  data-testid="menuGroup">', $html, 'The agreement\'s page draws the menu\'s tick to press.');
        $this->assertStringNotContainsString('data-testid="menuNoPermission"', $html);
    }

    public function test_a_stewards_document_page_leads_back_to_the_certification_that_carries_it(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondTo('GET', '/api/v1/certifications', ['documentId' => A::id('page')], 200, A::list([self::certification()]));

        $head = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentHead');

        $this->assertStringContainsString('href="'.url($this->certificationPage()).'" title="Back to Track saw" data-testid="back"', $head);
        $this->assertStringNotContainsString('href="'.url('/admin/documents').'"', $head);
    }

    public function test_an_admin_who_reads_every_document_is_led_back_to_the_list(): void
    {
        $this->signInHolding(['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create']);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondTo('GET', '/api/v1/certifications', ['documentId' => A::id('page')], 200, A::list([self::certification()]));

        $head = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentHead');

        $this->assertStringContainsString('href="'.url('/admin/documents').'" title="Back to Documents" data-testid="back"', $head);
    }

    public function test_where_it_is_shown_says_what_carries_it_each_a_link_and_nothing_where_nothing_does(): void
    {
        $this->signInHolding(['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create']);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondTo('GET', '/api/v1/programs', ['documentId' => A::id('page')], 200, A::list([ProgramAnswers::program('program', ['name' => 'Safety class one'])]));
        $this->api->respondTo('GET', '/api/v1/certifications', ['documentId' => A::id('page')], 200, A::list([self::certification()]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondTo('GET', '/api/v1/programs', ['documentId' => A::id('page')], 200, A::list([]));
        $this->api->respondTo('GET', '/api/v1/certifications', ['documentId' => A::id('page')], 200, A::list([]));

        $carried = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentDetails');
        $alone = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentDetails');

        $this->assertMatchesRegularExpression('#Carried by:\s*<a href="'.preg_quote(url('/admin/programs/'.A::id('program')), '#').'">Safety class one</a>,\s*<a href="'.preg_quote(url('/admin/certifications/'.A::id('saw')), '#').'">Track saw</a>#', $carried);
        $this->assertMatchesRegularExpression('#id="documentInMenu" name="inMenu" value="1" checked#', $carried);
        $this->assertStringNotContainsString('Carried by', $alone);
    }

    public function test_the_people_registered_for_a_class_of_its_program_are_offered_sent_and_drawn(): void
    {
        $this->signInHolding(['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create']);
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification()]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondTo('GET', '/api/v1/programs', ['documentId' => A::id('page')], 200, A::list([]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respondTo('GET', '/api/v1/programs', ['documentId' => A::id('page')], 200, A::list([ProgramAnswers::program('program', ['name' => 'Safety class one'])]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'programRegistrants', 'record' => null]]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'programRegistrants', 'record' => null]]));

        $alone = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();
        $carried = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();
        $this->from(url('/admin/documents/'.A::id('page')))->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "Read it.\n",
            'audience' => 'programRegistrants', 'inMenu' => '1', 'etag' => self::TAG, IdempotencyKeys::FIELD => self::KEY])->assertRedirect('/admin/documents/'.A::id('page'));
        $shown = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="audience" value="programRegistrants"[^>]*>\s*<span>People registered for a class of its program</span>\s*<small class="form-hint d-block" id="[^"]+">'.preg_quote(DocumentWords::NO_PROGRAM_YET, '#').'</small>#', $alone);
        $this->assertStringContainsString('People registered for a class of its program', $carried);
        $this->assertStringNotContainsString(DocumentWords::NO_PROGRAM_YET, $carried);
        $sent = $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'));
        $this->assertSame([['audience' => ['set' => 'programRegistrants']]], array_column($sent, 'body'));
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'A text left as it was is not sent.');
        $this->assertStringContainsString('People registered for a class of its program', InPlace::part($shown, 'documentDetails'));
    }

    /**
     * The program's page.
     */
    private function programPage(): string
    {
        return '/admin/programs/'.A::id('program');
    }

    /**
     * The certification's page.
     */
    private function certificationPage(): string
    {
        return '/admin/certifications/'.A::id('saw');
    }

    /**
     * A program's Edit sent with each field as it was drawn, but those typed otherwise.
     *
     * @param  array<string, mixed>  $typed  The fields typed otherwise than drawn.
     * @return array<string, mixed>
     */
    private static function programForm(array $typed = []): array
    {
        $drawn = ['name' => 'Safety class one', 'description' => 'Sample text.', 'lengthMinutes' => '90', 'seats' => '12'];

        return [...$drawn, 'currency' => 'USD', 'drawn' => $drawn, 'etag' => ProgramAnswers::ETAG, ...$typed];
    }

    /**
     * Script the reads of one drawing of the program's page.
     *
     * @param  list<array<string, mixed>>  $documents  The documents the program carries, as its read gives them.
     */
    private function scriptProgram(array $documents): void
    {
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['documents' => $documents]));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program').'/instructors', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
    }

    /**
     * A document as a program's or a certification's read names it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  bool  $mustBeSigned  Whether it must be signed.
     * @return array<string, mixed>
     */
    private static function summary(string $word, string $title, bool $mustBeSigned): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => $mustBeSigned, 'linkUrl' => null];
    }

    /**
     * A row of the list of documents.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function heading(string $word, string $title, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'description' => '', 'audience' => null, 'audienceInUse' => true, 'inMenu' => true, 'signing' => null, 'version' => 1,
            'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], ...$fields];
    }

    /**
     * A document as the API gives it, which its caller may change.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => self::TAG, 'title' => 'Sample shop rules', 'description' => '', 'body' => "Read it.\n",
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true, 'files' => [['id' => A::id('rulesFile'), 'etag' => '"r597e2a758fac532766254fecdc72c81a"', 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 1500, 'putAt' => A::MOMENT]], ...$fields];
    }

    /**
     * The certification, as its read gives it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function certification(array $fields = []): array
    {
        return [
            'id' => A::id('saw'),
            'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => 'Track saw', 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields,
        ];
    }
}
