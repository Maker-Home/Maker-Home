<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Certifications\ChangeCertificationDocuments;
use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Controllers\Admin\Courses\ChangeCourseDocuments;
use App\Http\Controllers\Admin\Documents\DocumentWords;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Http\Middleware\AnswerModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CourseAnswers;
use Tests\Support\InPlace;

/**
 * The documents a course and a certification carry, on the admin's screens (docs/design.md CNT-7, CNT-1,
 * PRM-5), with the client faked: the card Documents of a course's and of a certification's page, in their
 * order with "Must be signed", and with none; Choose documents, its ticks in order, its save of
 * `documentIds` alone redrawing the card, ordered by the positions sent, and a refusal drawn in the modal
 * with the ticks and positions put back; a
 * certification's New document, starting at its holders, sent with its key; a steward's document page,
 * opened where the document says they may change it and refused where it does not, its Edit sending the
 * tag, its Delete and menu's button disabled; "Carried by" on Where it is shown; and the audience of the
 * people registered for a class of its course.
 */
final class CarriedDocumentsScreensTest extends AdminScreenTestCase
{
    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The version tag of the document as the API answers it. */
    private const string TAG = '"rfc7b2ede966456b3d0dbb0385a735411"';

    /** What a person who manages courses holds. */
    private const array COURSES = ['events.course.view', 'events.course.manage'];

    /** What an area's steward holds: no permission over documents at all. */
    private const array STEWARD = ['certifications.certification.view', 'certifications.certification.manage'];

    public function test_a_courses_card_lists_its_documents_in_order_with_those_that_must_be_signed_and_says_none_where_it_carries_none(): void
    {
        $this->signInHolding(self::COURSES);
        $this->scriptCourse([self::summary('handout', 'Sample handout', false), self::summary('rules', 'Sample rules', true)]);
        $this->signInHolding(self::COURSES);
        $this->scriptCourse([]);

        $carrying = InPlace::part((string) $this->get($this->coursePage())->assertOk()->getContent(), ChangeCourseDocuments::PART);
        $none = InPlace::part((string) $this->get($this->coursePage())->assertOk()->getContent(), ChangeCourseDocuments::PART);

        $this->assertMatchesRegularExpression('#href="'.preg_quote(url('/admin/documents/'.A::id('handout')), '#').'">Sample handout</a>\s*</li>.*href="'.preg_quote(url('/admin/documents/'.A::id('rules')), '#').'">Sample rules</a>\s*<span[^>]*data-testid="mustBeSigned">Must be signed</span>#s', $carrying);
        $this->assertSame(1, substr_count($carrying, 'Must be signed'));
        $this->assertStringContainsString('href="'.url($this->coursePage().'/documents').'" data-mh-modal="" data-mh-target="'.ChangeCourseDocuments::REDRAWN.'" data-testid="chooseCourseDocuments">Choose documents</a>', $carrying);
        $this->assertStringContainsString('No documents. Documents people get with this course, such as handouts or a waiver to sign, are listed here.', $none);
    }

    public function test_choose_documents_is_drawn_disabled_for_a_person_who_may_not_manage_courses(): void
    {
        $this->signInHolding(['events.course.view']);
        $this->scriptCourse([]);

        $card = InPlace::part((string) $this->get($this->coursePage())->assertOk()->getContent(), ChangeCourseDocuments::PART);

        InPlace::assertDisabledIn($card, 'chooseCourseDocuments');
    }

    public function test_the_courses_choice_ticks_those_it_carries_first_in_its_order_and_the_rest_by_title_leaving_out_deleted_ones(): void
    {
        $this->signInHolding(self::COURSES);
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course', ['documents' => [self::summary('rules', 'Zebra rules', true), self::summary('handout', 'Handout', false)]]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([
            self::heading('alpha', 'Alpha notes'), self::heading('handout', 'Handout'), self::heading('gone', 'Gone sheet', ['retiredAt' => A::MOMENT]),
            self::heading('beta', 'Beta notes', ['signing' => ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null]]), self::heading('rules', 'Zebra rules'),
        ]));

        $form = $this->get($this->coursePage().'/documents');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Choose documents', 'Documents people get with Safety class one,', 'Zebra rules', 'Handout', 'Alpha notes', 'Beta notes', 'Must be signed']);
        $form->assertDontSee('Gone sheet');
        $html = (string) $form->getContent();
        $this->assertSame(2, substr_count($html, 'checked'));
        $this->assertMatchesRegularExpression('#value="'.A::id('rules').'" checked>.*value="'.A::id('handout').'" checked>.*value="'.A::id('alpha').'"\s*>.*value="'.A::id('beta').'"\s*>#s', $html);
        $this->assertStringContainsString('action="'.url($this->coursePage().'/documents').'"', $html);
        $this->assertStringContainsString('name="_method" value="PUT"', $html);
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/documents')[0]['query']);
    }

    public function test_the_courses_save_sends_the_documents_alone_with_the_courses_tag_and_redraws_the_card_and_the_head_in_place(): void
    {
        $this->signInHolding(self::COURSES);
        $page = url($this->coursePage());
        $this->api->answer('PATCH', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course'));
        $this->scriptCourse([self::summary('beta', 'Beta notes', false), self::summary('alpha', 'Alpha notes', false)]);

        $this->call('PUT', $this->coursePage().'/documents', ['etag' => CourseAnswers::ETAG, 'documentIdsDrawn' => '1', 'documentIds' => [A::id('beta'), A::id('alpha')]], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ChangeCourseDocuments::REDRAWN))->assertOk()->getContent();

        $sent = $this->api->callsTo('PATCH', '/api/v1/courses/'.A::id('course'));
        $this->assertSame([['documentIds' => [A::id('beta'), A::id('alpha')]]], array_column($sent, 'body'));
        $this->assertSame(CourseAnswers::ETAG, $sent[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-testid="retireCourse"', InPlace::part($html, 'courseHead'), 'The head, whose Delete carries the course\'s tag, is drawn again with it.');
        $this->assertStringContainsString('Beta notes', InPlace::part($html, ChangeCourseDocuments::PART));
        $this->assertStringContainsString('data-testid="done">The documents were saved.</div>', $html);
    }

    public function test_a_refused_choice_is_drawn_in_the_modal_in_the_servers_words_with_the_ticks_sent_first(): void
    {
        $this->signInHolding(self::COURSES);
        $this->api->answer('PATCH', '/api/v1/courses/'.A::id('course'), 422, A::refusal('unknownReference', 'One of those documents is not there.', ['documentIds.1' => 'There is no such document.']));
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course'));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('alpha', 'Alpha notes'), self::heading('beta', 'Beta notes')]));

        $this->from(url($this->coursePage()))->put($this->coursePage().'/documents', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'documentIdsDrawn' => '1', 'documentIds' => [A::id('beta'), A::id('alpha')]], [AnswerModal::HEADER => '1'])
            ->assertRedirect($this->coursePage().'/documents');
        $html = (string) $this->get($this->coursePage().'/documents')->assertOk()->getContent();

        $this->assertStringContainsString('One of those documents is not there.', $html);
        $this->assertMatchesRegularExpression('#value="'.A::id('beta').'" checked>.*value="'.A::id('alpha').'" checked>\s*<span class="form-check-label">Alpha notes</span>\s*<span class="invalid-feedback d-block">There is no such document\.</span>#s', $html);
    }

    public function test_the_courses_choice_numbers_the_ticked_ones_in_order_and_says_a_check_in_asks_them_in_this_order(): void
    {
        $this->signInHolding(self::COURSES);
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course', ['documents' => [self::summary('rules', 'Zebra rules', true), self::summary('handout', 'Handout', false)]]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('alpha', 'Alpha notes'), self::heading('handout', 'Handout'), self::heading('rules', 'Zebra rules')]));

        $html = (string) $this->get($this->coursePage().'/documents')->assertOk()->getContent();

        $this->assertStringContainsString('such as handouts or a waiver. They are shown in this order, up to 20. Those marked Must be signed are signed at check-in, in this order.', $html);
        $this->assertMatchesRegularExpression('#name="documentPositions\['.A::id('rules').'\]" value="1".*name="documentPositions\['.A::id('handout').'\]" value="2".*name="documentPositions\['.A::id('alpha').'\]" value=""#s', $html);
        $this->assertSame(3, substr_count($html, 'data-testid="documentPosition"'));
        $this->assertStringContainsString('src="/assets/orderRows.js?v=', $html);
    }

    public function test_the_courses_save_sends_the_documents_in_the_order_of_their_positions_a_missing_or_bad_one_last_and_equal_ones_as_drawn(): void
    {
        $this->signInHolding(self::COURSES);
        $page = url($this->coursePage());
        $this->api->answer('PATCH', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course'));

        $this->call('PUT', $this->coursePage().'/documents', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"',
            'documentIdsDrawn' => '1',
            'documentIds' => [A::id('alpha'), A::id('beta'), A::id('gamma'), A::id('delta'), A::id('omega')],
            'documentPositions' => [A::id('alpha') => '', A::id('beta') => '3', A::id('gamma') => 'two', A::id('delta') => '1', A::id('omega') => '3', A::id('unticked') => '1'],
        ], [], [], InPlace::fromModal($page))->assertNoContent();

        $this->assertSame([['documentIds' => [A::id('delta'), A::id('beta'), A::id('omega'), A::id('alpha'), A::id('gamma')]]], array_column($this->api->callsTo('PATCH', '/api/v1/courses/'.A::id('course')), 'body'));
    }

    public function test_a_refused_choice_draws_back_the_ticks_and_positions_sent_in_the_order_they_set(): void
    {
        $this->signInHolding(self::COURSES);
        $this->api->answer('PATCH', '/api/v1/courses/'.A::id('course'), 422, A::refusal('unknownReference', 'One of those documents is not there.', ['documentIds.0' => 'There is no such document.']));
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course'));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('alpha', 'Alpha notes'), self::heading('beta', 'Beta notes'), self::heading('gamma', 'Gamma notes')]));

        $this->from(url($this->coursePage()))->put($this->coursePage().'/documents', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"',
            'documentIdsDrawn' => '1', 'documentIds' => [A::id('alpha'), A::id('beta')], 'documentPositions' => [A::id('alpha') => '7', A::id('beta') => '2', A::id('gamma') => ''],
        ], [AnswerModal::HEADER => '1'])->assertRedirect($this->coursePage().'/documents');
        $html = (string) $this->get($this->coursePage().'/documents')->assertOk()->getContent();

        $this->assertSame([['documentIds' => [A::id('beta'), A::id('alpha')]]], array_column($this->api->callsTo('PATCH', '/api/v1/courses/'.A::id('course')), 'body'));
        $this->assertMatchesRegularExpression('#value="'.A::id('beta').'" checked>\s*<span class="form-check-label">Beta notes</span>\s*<span class="invalid-feedback d-block">There is no such document\.</span>'
            .'.*name="documentPositions\['.A::id('beta').'\]" value="2".*value="'.A::id('alpha').'" checked>.*name="documentPositions\['.A::id('alpha').'\]" value="7"'
            .'.*value="'.A::id('gamma').'"\s*>.*name="documentPositions\['.A::id('gamma').'\]" value=""#s', $html);
    }

    public function test_a_certifications_choice_numbers_the_ticked_ones_and_its_save_sends_them_in_the_order_of_their_positions(): void
    {
        $this->signInHolding(self::STEWARD);
        $page = url($this->certificationPage());
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification(['documents' => [self::summary('procedure', 'Table saw procedure', false), self::summary('handbook', 'Handbook', false)]]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('handbook', 'Handbook'), self::heading('procedure', 'Table saw procedure')]));
        $this->api->answer('PATCH', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());

        $form = (string) $this->get($this->certificationPage().'/documents')->assertOk()->getContent();
        $this->call('PUT', $this->certificationPage().'/documents', [
            'etag' => self::TAG, 'documentIdsDrawn' => '1', 'documentIds' => [A::id('procedure'), A::id('handbook')], 'documentPositions' => [A::id('procedure') => '2', A::id('handbook') => '1'],
        ], [], [], InPlace::fromModal($page))->assertNoContent();

        $this->assertStringContainsString('such as a tool&#039;s procedure. They are shown in this order, up to 20.', $form);
        $this->assertStringNotContainsString('signed at check-in', $form);
        $this->assertMatchesRegularExpression('#name="documentPositions\['.A::id('procedure').'\]" value="1".*name="documentPositions\['.A::id('handbook').'\]" value="2"#s', $form);
        $this->assertSame([['documentIds' => [A::id('handbook'), A::id('procedure')]]], array_column($this->api->callsTo('PATCH', '/api/v1/certifications/'.A::id('saw')), 'body'));
    }

    public function test_a_certifications_page_loads_the_script_that_orders_the_documents_in_its_modal(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());

        $this->assertStringContainsString('src="/assets/orderRows.js?v=', (string) $this->get($this->certificationPage())->assertOk()->getContent());
    }

    public function test_a_certifications_card_lists_its_documents_and_offers_new_document_and_choose_documents(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification(['documents' => [self::summary('procedure', 'Table saw procedure', false)]]));

        $card = InPlace::part((string) $this->get($this->certificationPage())->assertOk()->getContent(), ChangeCertificationDocuments::PART);

        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('procedure')).'">Table saw procedure</a>', $card);
        $this->assertStringContainsString('href="'.url($this->certificationPage().'/documents/new').'" data-mh-modal="" data-mh-page="" data-testid="newCertificationDocument">New document</a>', $card);
        $this->assertStringContainsString('href="'.url($this->certificationPage().'/documents').'" data-mh-modal="" data-mh-target="'.ShowCertification::DOCUMENTS_SAVED.'" data-testid="chooseCertificationDocuments">Choose documents</a>', $card);
    }

    public function test_new_document_and_choose_documents_are_drawn_disabled_for_a_person_who_may_not_manage_certifications(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());

        $card = InPlace::part((string) $this->get($this->certificationPage())->assertOk()->getContent(), ChangeCertificationDocuments::PART);

        InPlace::assertDisabledIn($card, 'newCertificationDocument');
        InPlace::assertDisabledIn($card, 'chooseCertificationDocuments');
        $this->assertStringContainsString('No documents. Documents people get with this certification, such as a tool\'s procedure, are listed here.', $card);
    }

    public function test_a_certifications_choice_saved_sends_the_documents_alone_and_a_stewards_refusal_is_drawn_in_the_modal(): void
    {
        $this->signInHolding(self::STEWARD);
        $page = url($this->certificationPage());
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification(['documents' => [self::summary('procedure', 'Table saw procedure', false)]]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('handbook', 'Handbook'), self::heading('procedure', 'Table saw procedure')]));
        $this->api->answer('PATCH', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());
        $this->api->answer('PATCH', '/api/v1/certifications/'.A::id('saw'), 403, A::refusal('permissionMissing', 'You may not choose a document you do not write.', ['documentIds.0' => 'You may not choose this document.'], 'messages.document.manage'));
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());

        $form = (string) $this->get($this->certificationPage().'/documents')->assertOk()->getContent();
        $this->call('PUT', $this->certificationPage().'/documents', ['documentIdsDrawn' => '1', 'documentIds' => [A::id('procedure')], 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->from($page)->put($this->certificationPage().'/documents', ['documentIdsDrawn' => '1', 'documentIds' => [A::id('handbook')], 'etag' => self::TAG], [AnswerModal::HEADER => '1'])
            ->assertRedirect($this->certificationPage().'/documents');
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('handbook', 'Handbook'), self::heading('procedure', 'Table saw procedure')]));
        $refused = (string) $this->get($this->certificationPage().'/documents')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#value="'.A::id('procedure').'" checked>.*value="'.A::id('handbook').'"\s*>#s', $form);
        $this->assertSame([['documentIds' => [A::id('procedure')]], ['documentIds' => [A::id('handbook')]]], array_column($this->api->callsTo('PATCH', '/api/v1/certifications/'.A::id('saw')), 'body'));
        $this->assertStringContainsString('You may not choose a document you do not write.', $refused);
        $this->assertMatchesRegularExpression('#value="'.A::id('handbook').'" checked>.*You may not choose this document\..*value="'.A::id('procedure').'"\s*>#s', $refused);
    }

    public function test_new_document_starts_for_the_holders_of_the_certification_and_is_sent_with_its_key_and_no_tag_on_to_its_page(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('saw'), 200, self::certification());
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification()]));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->answer('POST', '/api/v1/certifications/'.A::id('saw').'/documents', 201, self::document(['id' => A::id('made'), 'inMenu' => false]));

        $form = $this->get($this->certificationPage().'/documents/new');
        $made = $this->from(url($this->certificationPage()))->post($this->certificationPage().'/documents', [
            'title' => 'Table saw procedure', 'body' => "Keep the guard on.\n", 'audience' => 'certificationHolders', 'certificationId' => A::id('saw'), IdempotencyKeys::FIELD => self::KEY,
        ]);

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['New document', 'For Table saw. It is kept as version 1, not in the menu', 'Title', 'Body', 'Who can read it', 'Preview']);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#name="audience" value="certificationHolders" checked>#', $html);
        $this->assertMatchesRegularExpression('#<option value="'.A::id('saw').'" selected>Table saw</option>#', $html);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $html);
        $this->assertStringContainsString('action="'.url($this->certificationPage().'/documents').'"', $html);
        $this->assertStringNotContainsString('data-testid="documentInMenu"', $html);
        $made->assertRedirect('/admin/documents/'.A::id('made'));
        $sent = $this->api->callsTo('POST', '/api/v1/certifications/'.A::id('saw').'/documents');
        $this->assertSame(['title' => 'Table saw procedure', 'body' => "Keep the guard on.\n", 'audience' => ['set' => 'certificationHolders', 'recordId' => A::id('saw')]], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->assertArrayNotHasKey('If-Match', $sent[0]['headers']);
    }

    public function test_a_steward_opens_a_document_the_server_says_they_may_change_and_its_edit_sends_the_tag(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4]));

        $page = $this->get('/admin/documents/'.A::id('page'));
        $edit = $this->get('/admin/documents/'.A::id('page').'/edit');
        $this->from(url('/admin/documents/'.A::id('page').'/edit'))->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "New text.\n", 'etag' => self::TAG, IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        self::assertAdminPage($edit);
        $edit->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertSame(self::TAG, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0]['headers']['If-Match']);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="editPage">Edit</a>', $html);
        InPlace::assertDisabledIn(InPlace::part($html, 'documentMenu'), 'changeMenu');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentHead'), 'retirePage');
    }

    public function test_a_steward_is_refused_a_document_the_server_says_they_may_not_change(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false]]));

        foreach (['', '/edit', '/audience', '/versions', '/files/new'] as $path) {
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
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answerFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), '%PDF-1.4 rules', 'application/pdf', 'rules.pdf');
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false]]));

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
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->sessionId, self::STEWARD));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false]]));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $refused = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertDontSee('Sample shop rules');
    }

    public function test_an_agreements_manager_alone_may_delete_an_agreement_and_change_its_menu_where_a_steward_may_not(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => null, 'signing' => ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null]]));

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertStringContainsString('Delete this document?', InPlace::part($html, 'documentHead'));
        $this->assertStringContainsString('action="'.url('/admin/documents/'.A::id('page').'/menu').'"', InPlace::part($html, 'documentMenu'));
        $this->assertStringNotContainsString(NoPermission::WORDS, InPlace::part($html, 'documentHead').InPlace::part($html, 'documentMenu'));
    }

    public function test_a_stewards_document_page_leads_back_to_the_certification_that_carries_it(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['certifications' => [['id' => A::id('saw'), 'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => 'Table saw']]]));

        $head = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentHead');

        $this->assertMatchesRegularExpression('#href="'.preg_quote(url($this->certificationPage()), '#').'">.*Table saw</a>#s', $head);
        $this->assertStringNotContainsString('href="'.url('/admin/documents').'"', $head);
    }

    public function test_an_admin_who_reads_every_document_is_led_back_to_the_list(): void
    {
        $this->signInHolding(['messages.document.viewAll', 'messages.document.manage']);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['certifications' => [['id' => A::id('saw'), 'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => 'Table saw']]]));

        $head = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentHead');

        $this->assertMatchesRegularExpression('#href="'.preg_quote(url('/admin/documents'), '#').'">.*Documents</a>#s', $head);
    }

    public function test_where_it_is_shown_says_what_carries_it_each_a_link_and_nothing_where_nothing_does(): void
    {
        $this->signInHolding(['messages.document.viewAll', 'messages.document.manage']);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document([
            'courses' => [['id' => A::id('course'), 'etag' => '"r69a781824cc8105f0dce0d8d8e1d2e2d"', 'name' => 'Safety class one']],
            'certifications' => [['id' => A::id('saw'), 'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => 'Table saw']],
        ]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $carried = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentMenu');
        $alone = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), 'documentMenu');

        $this->assertMatchesRegularExpression('#Carried by:\s*<a href="'.preg_quote(url('/admin/courses/'.A::id('course')), '#').'">Safety class one</a>,\s*<a href="'.preg_quote(url('/admin/certifications/'.A::id('saw')), '#').'">Table saw</a>#', $carried);
        $this->assertStringContainsString('Remove from the menu', $carried);
        $this->assertStringNotContainsString('Carried by', $alone);
    }

    public function test_the_people_registered_for_a_class_of_its_course_are_offered_sent_and_drawn(): void
    {
        $this->signInHolding(['messages.document.viewAll', 'messages.document.manage']);
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['courses' => [['id' => A::id('course'), 'etag' => '"r69a781824cc8105f0dce0d8d8e1d2e2d"', 'name' => 'Safety class one']]]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'courseRegistrants', 'recordId' => null]]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'courseRegistrants', 'recordId' => null]]));

        $alone = (string) $this->get('/admin/documents/'.A::id('page').'/audience')->assertOk()->getContent();
        $carried = (string) $this->get('/admin/documents/'.A::id('page').'/audience')->assertOk()->getContent();
        $this->from(url('/admin/documents/'.A::id('page').'/audience'))->patch('/admin/documents/'.A::id('page').'/audience', ['audience' => 'courseRegistrants', 'etag' => self::TAG])
            ->assertRedirect('/admin/documents/'.A::id('page'));
        $shown = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="audience" value="courseRegistrants"\s*>\s*<span class="form-check-label">People registered for a class of its course</span>\s*<span class="form-hint d-block" data-testid="noCourseYet">'.preg_quote(DocumentWords::NO_COURSE_YET, '#').'</span>#', $alone);
        $this->assertStringContainsString('People registered for a class of its course', $carried);
        $this->assertStringNotContainsString(DocumentWords::NO_COURSE_YET, $carried);
        $sent = $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'));
        $this->assertSame([['audience' => ['set' => 'courseRegistrants']]], array_column($sent, 'body'));
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match']);
        $this->assertStringContainsString('People registered for a class of its course', InPlace::part($shown, 'documentAudience'));
        $this->assertStringContainsString('data-mh-target="'.ShowDocument::AUDIENCE.'"', $shown);
    }

    /**
     * The course's page.
     */
    private function coursePage(): string
    {
        return '/admin/courses/'.A::id('course');
    }

    /**
     * The certification's page.
     */
    private function certificationPage(): string
    {
        return '/admin/certifications/'.A::id('saw');
    }

    /**
     * Script the reads of one drawing of the course's page.
     *
     * @param  list<array<string, mixed>>  $documents  The documents the course carries, as its read gives them.
     */
    private function scriptCourse(array $documents): void
    {
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course', ['documents' => $documents]));
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course').'/instructors', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/rosterTypes', 200, EventsScreenTestCase::rosterTypes());
    }

    /**
     * A document as a course's or a certification's read names it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  bool  $mustBeSigned  Whether it must be signed.
     * @return array<string, mixed>
     */
    private static function summary(string $word, string $title, bool $mustBeSigned): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'mustBeSigned' => $mustBeSigned];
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
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'audience' => null, 'audienceInUse' => true, 'inMenu' => true, 'signing' => null, 'version' => 1,
            'changedAt' => A::MOMENT, 'retiredAt' => null, 'yours' => ['mayChange' => true], ...$fields];
    }

    /**
     * A document as the API gives it, which its caller may change.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => self::TAG, 'title' => 'Sample shop rules', 'body' => "Read it.\n",
            'audience' => ['set' => 'goodStanding', 'recordId' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'yours' => ['mayChange' => true], 'audienceInUse' => true, 'files' => [['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 1500, 'putAt' => A::MOMENT]], 'courses' => [], 'certifications' => [], ...$fields];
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
            'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => 'Table saw', 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => false, 'requiresIdCheck' => false, 'removesFromCourseChannel' => false,
            'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'],
            'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, ...$fields,
        ];
    }
}
