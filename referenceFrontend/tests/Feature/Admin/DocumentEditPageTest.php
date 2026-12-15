<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Routing\Router;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\DefaultButton;

/**
 * The page that writes a document's text, and the document's one Edit (docs/design.md CNT-1, CNT-7, AGR-1,
 * SEC-19), with the client faked: New document and the Edit of a text, each a page at the full width whose
 * text area holds the Markdown the editor is drawn over, with no inline script or style; the text area sent
 * alone, as with script off, saved with its line breaks kept and the editor's switch never read; a
 * document in the older marks loaded unchanged, with the line that says it is now read as Markdown; who can
 * read it and the menu's tick saved with the text in one save, the version first and then the document's
 * change, each only where it changed and each with the tag the call before answered; a text sent as it
 * was loaded, an older one among them, publishing no version; who can read an agreement, a missing
 * audience and the menu's tick of a person whose roles do not manage the document never read; a refusal
 * of the second call after the version saved, drawn with what was typed, the tag of the document as it
 * now stands, the line that says what was saved and a new key; the text typed kept on every refusal, with
 * the tag it was sent with; the menu's tick drawn disabled kept as the document has it after Preview; the
 * presses, the forms and the development page this page replaced, gone; and the editor's committed files
 * the ones their README names.
 */
final class DocumentEditPageTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page reads the three lists Who can read it is chosen from, where it is drawn to choose from: empty here unless a test says.
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create'];

    /** The version tag of the document as the API answers it. */
    private const string TAG = '"rfc7b2ede966456b3d0dbb0385a735411"';

    /** The version tag of the document once its new version is published. */
    private const string PUBLISHED = '"r00000000000000000000000000000004"';

    /** The version tag of the document once who can read it or the menu changed. */
    private const string CHANGED = '"r00000000000000000000000000000005"';

    /** The permissions of a steward of a certification, whom a document may name as one who may change it, and whose roles manage no document. */
    private const array STEWARD = ['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create'];

    /** The idempotency key the form was drawn with. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The text the document stands at. */
    private const string BODY = "# Before you start\nRead *all* of it.\n";

    /**
     * A document as the API gives it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => self::TAG, 'title' => 'Sample shop rules', 'description' => '', 'body' => self::BODY, 'bodyFormat' => 'markdown',
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true, 'files' => [], ...$fields];
    }

    /** The document's page. */
    private static function page(): string
    {
        return '/admin/documents/'.A::id('page');
    }

    /**
     * What Edit sends as it was drawn: the title and the text as they stand, who can read it and the menu's
     * tick, the tag and a key.
     *
     * @param  array<string, string>  $fields  Fields to put in place of the defaults.
     * @return array<string, string>
     */
    private static function sent(array $fields = []): array
    {
        return ['title' => 'Sample shop rules', 'body' => self::BODY, 'audience' => 'goodStanding', 'inMenu' => '1', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32), ...$fields];
    }

    /** Answer the three lists Who can read it is chosen from, as often as the page is drawn. */
    private function answerChoices(): void
    {
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
    }

    /**
     * Asserts that a page carries no inline script, no style element and no style attribute, which the
     * content security policy refuses.
     *
     * @param  string  $html  The page.
     */
    private function assertNothingInline(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'Every script is a file.');
        $this->assertDoesNotMatchRegularExpression('#<style[\s>]#i', $html, 'No style element.');
        $this->assertDoesNotMatchRegularExpression('#\sstyle\s*=#i', $html, 'No style attribute.');
        $this->assertDoesNotMatchRegularExpression('#\son[a-z]+\s*=#i', $html, 'No handler written in the markup.');
    }

    public function test_new_document_and_edit_are_pages_at_the_full_width_whose_text_area_holds_the_markdown_with_nothing_inline(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => "<b>typed</b>\n\nA line  \nbroken.\n"]));

        $new = (string) $this->get('/admin/documents/new')->assertOk()->getContent();
        $edit = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-record-head', $edit, 'The document\'s page is its form, under the record head.');
        $this->assertStringContainsString('data-mh-record-head', $new, 'New document is a page under the record head.');
        foreach ([$new, $edit] as $html) {
            $this->assertMatchesRegularExpression('#<textarea class="form-control" id="document-body" name="body" rows="20"\s+data-mh-document-editor\s+data-mh-document-files="[^"]*"\s+(data-mh-document-files-from="documentFiles"\s+)?aria-describedby="document-body-hint"\s+data-testid="documentBody">#', $html);
            $this->assertStringContainsString('<div class="form-hint" id="document-body-hint" data-testid="previewTells">Written in Markdown. Preview shows the document as members will read it.</div>', $html);
            $this->assertStringContainsString('<script src="/assets/documentEditor.js?v=', $html);
            $this->assertNothingInline($html);
            $this->assertSame('saveOnEnter', DefaultButton::of($html, DocumentForm::FORM_ID)?->getAttribute('data-testid'), 'Enter in a field of the form presses Save\'s twin, not Preview.');
        }
        $this->assertStringContainsString("data-testid=\"documentBody\">\n</textarea>", $new, 'A new document starts empty.');
        $this->assertStringContainsString("data-testid=\"documentBody\">\n".e("<b>typed</b>\n\nA line  \nbroken.\n").'</textarea>', $edit, 'The text area holds the text as it stands, escaped, its two spaces kept.');
        $this->assertStringContainsString('data-mh-document-files="[]"', $new, 'A new document has no file to insert yet.');
    }

    public function test_the_text_area_sent_alone_as_with_script_off_saves_its_line_breaks_and_the_editors_switch_is_not_read(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4, 'etag' => self::PUBLISHED]));

        $this->patch(self::page(), self::sent(['body' => "First line  \r\nsecond line with <b>markup</b>.", 'mode-toggle-1' => 'on']))->assertRedirect(self::page());

        $calls = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions');
        $this->assertSame(['title' => 'Sample shop rules', 'body' => "First line  \nsecond line with <b>markup</b>."], $calls[0]['body'], 'The text goes as typed, its line ends as line feeds and its break of two spaces kept.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
        $this->assertSame('Document saved', session('admin.done'));
    }

    public function test_a_document_in_the_older_marks_is_loaded_unchanged_with_the_line_that_says_it_is_now_read_as_markdown(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $marks = "**Bold** and *this*\nin one paragraph\n- a list\n";
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => $marks, 'bodyFormat' => 'marks']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => $marks, 'bodyFormat' => 'plain']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => $marks]));

        $inMarks = (string) $this->get(self::page())->assertOk()->getContent();
        $plain = (string) $this->get(self::page())->assertOk()->getContent();
        $markdown = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertStringContainsString("data-testid=\"documentBody\">\n".e($marks).'</textarea>', $inMarks, 'Nothing of the text is converted.');
        $this->assertStringContainsString('<div class="alert alert-info" role="status" data-testid="olderFormat">'.DocumentForm::OLDER_FORMAT.'</div>', $inMarks);
        $this->assertStringContainsString(DocumentForm::OLDER_FORMAT, $plain);
        $this->assertStringNotContainsString('data-testid="olderFormat"', $markdown);
    }

    public function test_who_can_read_it_and_the_menu_are_saved_after_the_text_in_one_change_each_call_with_the_tag_the_one_before_answered(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4, 'etag' => self::PUBLISHED]));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['version' => 4, 'etag' => self::CHANGED, 'inMenu' => false]));

        $this->patch(self::page(), self::sent(['body' => 'A new text.', 'audience' => 'roleHolders', 'roleId' => A::id('steward'), 'inMenu' => '0']))->assertRedirect(self::page());

        $version = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions');
        $change = $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'));
        $this->assertSame(['title' => 'Sample shop rules', 'body' => 'A new text.'], $version[0]['body']);
        $this->assertSame(self::TAG, $version[0]['headers']['If-Match'] ?? null, 'The text goes first, with the tag the form was drawn with.');
        $this->assertSame([['audience' => ['set' => 'roleHolders', 'recordId' => A::id('steward')], 'inMenu' => false]], array_column($change, 'body'), 'Who can read it and the menu go in one change.');
        $this->assertSame(self::PUBLISHED, $change[0]['headers']['If-Match'] ?? null, 'The change goes with the tag the version answered.');
        $this->assertSame('Document saved', session('admin.done'));
    }

    public function test_each_part_is_sent_only_where_it_changed(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED, 'inMenu' => false]));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED, 'audience' => null]));

        $this->patch(self::page(), self::sent(['inMenu' => '0']))->assertRedirect(self::page());
        $this->patch(self::page(), self::sent(['audience' => 'everyone']))->assertRedirect(self::page());
        $this->patch(self::page(), self::sent())->assertRedirect(self::page());

        $change = $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'));
        $this->assertSame([['inMenu' => false], ['audience' => null]], array_column($change, 'body'));
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $change), 'With no version before it, the change goes with the form\'s tag.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'A text left as it was writes no version.');
        $this->assertSame('Nothing changed', session('admin.done'));
    }

    public function test_a_change_refused_after_the_text_was_saved_draws_the_page_again_with_the_refusal_the_other_changes_saved_and_the_text_kept(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4, 'etag' => self::PUBLISHED, 'body' => 'A new text.']));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 422, A::refusal('unknownReference', 'That role is not on record.', ['audience.recordId' => 'Choose another role.']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['version' => 4, 'etag' => self::PUBLISHED, 'body' => 'A new text.']));

        $this->patch(self::page(), self::sent(['body' => 'A new text.', 'audience' => 'roleHolders', 'roleId' => A::id('goneRole')]))->assertRedirect(self::page());
        $form = $this->get(self::page());

        $html = (string) $form->assertOk()->getContent();
        $form->assertSeeInOrder(['That role is not on record.', SeveralCallSave::OTHERS_SAVED]);
        $this->assertStringContainsString('Choose another role.', $html, 'The refusal stands at its field.');
        $this->assertStringContainsString("data-testid=\"documentBody\">\nA new text.</textarea>", $html, 'The text is never lost.');
        $this->assertStringContainsString('name="audience" value="roleHolders" required checked', $html, 'What was chosen comes back.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::PUBLISHED).'">', $html, 'The form carries the tag of the document as it now stands.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_the_text_typed_comes_back_after_a_refusal_found_before_anything_is_sent_and_after_the_servers_refusal_of_the_version(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 400, A::refusal('invalidArgument', 'A text holds no control character.', ['body' => 'Remove the control character.']));

        $this->patch(self::page(), self::sent(['body' => 'Typed with no plan.', 'audience' => 'onPlan', 'planId' => '']))->assertRedirect(self::page());
        $early = (string) $this->get(self::page())->assertSee('Choose the plan whose members can read the document.')->getContent();
        $this->patch(self::page(), self::sent(['body' => 'Typed and refused.']))->assertRedirect(self::page());
        $refused = (string) $this->get(self::page())->getContent();

        $this->assertStringContainsString("data-testid=\"documentBody\">\nTyped with no plan.</textarea>", $early);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $early, 'The document changed meanwhile, and the form keeps the tag it was sent with.');
        $this->assertStringContainsString("data-testid=\"documentBody\">\nTyped and refused.</textarea>", $refused);
        $this->assertMatchesRegularExpression('#<textarea class="form-control is-invalid" id="document-body"#', $refused, 'The refusal is drawn at the text.');
        $this->assertStringContainsString('Remove the control character.', $refused);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $refused, 'With nothing saved, the form keeps the tag it was sent with, not the tag of the document as it now stands.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'The plan chosen with none named sent nothing.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
    }

    public function test_a_text_sent_as_it_was_loaded_publishes_no_version_an_older_one_among_them_and_only_what_changed_is_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $marks = "**Bold** and *this*\nin one paragraph\n- a list\n";
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => $marks, 'bodyFormat' => 'marks']));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED, 'body' => $marks, 'bodyFormat' => 'marks', 'inMenu' => false]));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED, 'body' => $marks, 'bodyFormat' => 'marks', 'audience' => null]));

        $this->patch(self::page(), self::sent(['body' => str_replace("\n", "\r\n", $marks), 'inMenu' => '0']))->assertRedirect(self::page());
        $menuAlone = session('admin.done');
        $this->patch(self::page(), self::sent(['body' => $marks, 'audience' => 'everyone']))->assertRedirect(self::page());
        $audienceAlone = session('admin.done');
        $this->patch(self::page(), self::sent(['body' => $marks]))->assertRedirect(self::page());

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'A text sent as it was loaded writes no version, its line ends aside.');
        $this->assertSame([['inMenu' => false], ['audience' => null]], array_column($this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'body'));
        $this->assertSame(['Document saved', 'Document saved', 'Nothing changed'], [$menuAlone, $audienceAlone, session('admin.done')]);
    }

    public function test_who_can_read_an_agreement_is_sent_as_any_documents_and_a_missing_audience_is_not_sent(): void
    {
        $this->signInHolding([...self::MANAGER, 'messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $agreement = self::document(['audience' => null, 'inMenu' => false, 'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => 365, 'holding' => false]]);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, $agreement);
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED, 'inMenu' => false]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::PUBLISHED]));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::CHANGED, 'inMenu' => false]));

        $this->patch(self::page(), self::sent(['audience' => 'roleHolders', 'roleId' => A::id('steward'), 'inMenu' => '0']))->assertRedirect(self::page());
        $missing = self::sent(['inMenu' => '0']);
        unset($missing['audience']);
        $this->patch(self::page(), $missing)->assertRedirect(self::page());

        $this->assertSame([['audience' => ['set' => 'roleHolders', 'recordId' => A::id('steward')]], ['inMenu' => false]], array_column($this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'body'), 'An agreement\'s audience is sent, and a missing one is never read as everyone.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_a_links_edit_by_a_person_whose_roles_do_not_manage_it_answers_the_menus_tick_posted_anyway_as_its_disabled_control(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => '', 'bodyFormat' => 'link', 'linkUrl' => 'https://video.example.org/laser-basics']));

        $this->patch(self::page(), ['title' => 'Sample shop rules', 'linkUrl' => 'https://video.example.org/laser-basics', 'audience' => 'goodStanding', 'inMenu' => '0', 'etag' => self::TAG, 'idempotencyKey' => self::KEY])
            ->assertRedirect(self::page());

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'The menu\'s tick posted anyway sends nothing.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
        $this->assertSame(NoPermission::WORDS, session('admin.refusal.message'));
    }

    public function test_after_the_version_saved_and_the_change_was_unavailable_the_form_takes_a_new_key_for_the_next_text(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['version' => 4, 'etag' => self::PUBLISHED, 'body' => 'A new text.']));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4, 'etag' => self::PUBLISHED, 'body' => 'A new text.']));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 5, 'etag' => self::CHANGED, 'body' => 'Another text.']));

        $this->patch(self::page(), self::sent(['body' => 'A new text.', 'inMenu' => '0', 'idempotencyKey' => self::KEY]))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $drawn = preg_match('#name="idempotencyKey" value="([0-9a-f]{32})"#', $html, $found) === 1 ? $found[1] : null;
        $this->patch(self::page(), self::sent(['body' => 'Another text.', 'etag' => self::PUBLISHED, 'idempotencyKey' => (string) $drawn]))->assertRedirect(self::page());

        $this->assertStringContainsString('<div class="alert alert-info" role="status" data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', $html);
        $this->assertNotNull($drawn);
        $this->assertNotSame(self::KEY, $drawn, 'The version published took the key it was sent with.');
        $versions = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions');
        $this->assertSame([self::KEY, $drawn], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $versions));
        $this->assertSame('Document saved', session('admin.done'));
    }

    public function test_after_preview_a_menus_tick_drawn_disabled_is_drawn_as_the_document_has_it(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->answerChoices();
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $sent = self::sent(['preview' => '1']);
        unset($sent['inMenu']);

        $this->patch(self::page(), $sent)->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="pagePreview"', $html);
        $this->assertMatchesRegularExpression('#<fieldset class="mb-0" disabled data-testid="menuGroup">#', $html);
        $this->assertMatchesRegularExpression('#name="inMenu" value="1" checked[^>]*data-testid="documentInMenu"#', $html, 'The document is in the menu, and its tick is drawn so.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
    }

    public function test_the_presses_and_forms_edit_replaced_and_the_development_page_are_gone(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $routes = $this->app->make(Router::class)->getRoutes();

        foreach (['admin.documents.audience', 'admin.documents.audience.change', 'admin.documents.menu.change', 'admin.documentEditor', 'admin.documentEditor.save'] as $name) {
            $this->assertNull($routes->getByName($name), $name.' is gone.');
        }
        $this->get(self::page().'/audience')->assertNotFound();
        $this->get('/admin/documentEditor')->assertNotFound();
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        foreach (['changeAudience', 'changeMenu', 'Add to the menu', 'Remove from the menu', '/audience"', '/menu"'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
    }

    public function test_the_committed_editor_files_the_page_loads_are_the_ones_their_readme_names_with_the_licence(): void
    {
        $folder = public_path('assets/vendor/stacks-editor');
        $files = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
        sort($files);
        $readme = (string) file_get_contents($folder.'/README.md');

        $this->assertSame(['LICENSE', 'README.md', 'app.bundle.js', 'styles.css'], $files);
        $this->assertStringContainsString('The MIT License', (string) file_get_contents($folder.'/LICENSE'));
        $this->assertStringContainsString('| Version | 1.1.0 |', $readme);
        $this->assertStringContainsString('sha512-ZvXy6QzKVFMQ/i2knf2V9qNUacgkEbqRcWOvjlDSK1B2olfK2Sx00LELe009AeP2WM5TE+gSC3cMDKbosyvrMQ==', $readme);
        foreach (['app.bundle.js', 'styles.css'] as $file) {
            $stated = preg_match('/SHA-256 of `'.preg_quote($file, '/').'` \| `([0-9a-f]{64})`/', $readme, $found) === 1 ? $found[1] : null;
            $this->assertNotNull($stated, "The README states the SHA-256 of {$file}.");
            $this->assertSame($stated, hash_file('sha256', $folder.'/'.$file), $file);
        }
    }
}
