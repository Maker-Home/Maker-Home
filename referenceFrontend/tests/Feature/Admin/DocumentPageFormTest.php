<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Documents\ChangeDocument;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A document's page, which is its form (docs/design.md CNT-1, CNT-7, AGR-1, AGR-3, D317), with the client
 * faked: who may change what on it, signing above all, for the five people who save it (a person who
 * manages documents and not agreements, one who manages agreements and not documents, one who may set
 * signing and not clear it, one who may change nothing, and a deleted document's page); each field's
 * refusal at its field, for each of the four calls; the order of the calls and the tag each carries; an
 * agreement's page publishing no version; the three types drawn in their sections; the two rounds of reads;
 * and a file added or removed leaving the form alone: its press names its own parts, the page read again
 * draws every field as it was drawn and carries the new tag, the server's guard stays whole, the form's tag,
 * key and token stand outside every section, and the Files card carries the list the editor reads.
 */
final class DocumentPageFormTest extends AdminScreenTestCase
{
    /** A person who manages documents and not agreements. */
    private const array DOCUMENTS = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create'];

    /** A person who manages agreements and not documents. */
    private const array AGREEMENTS = ['messages.documentSigning.edit', 'messages.documentSigning.delete'];

    /** A person who may set signing and not clear it. */
    private const array SETS_SIGNING = ['messages.documentSigning.edit'];

    /** A person who manages both. */
    private const array BOTH = [...self::DOCUMENTS, ...self::AGREEMENTS];

    /** The tag the document is read with. */
    private const string TAG = '"r000000000000000000000000000000a1"';

    /** The tag after signing was taken off. */
    private const string CLEARED = '"r000000000000000000000000000000b2"';

    /** The tag after a version was published. */
    private const string PUBLISHED = '"r000000000000000000000000000000c3"';

    /** The tag after who can read it or the menu changed. */
    private const string CHANGED = '"r000000000000000000000000000000d4"';

    /** The tag after signing was set. */
    private const string SIGNED = '"r000000000000000000000000000000e5"';

    /** The tag after a file was added. */
    private const string FILED = '"r000000000000000000000000000000f6"';

    /** The text the document stands at. */
    private const string BODY = "# Before you start\nRead it.\n";

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
    }

    /**
     * A text as the API gives it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function text(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => self::TAG, 'title' => 'Sample shop rules', 'description' => '', 'body' => self::BODY, 'bodyFormat' => 'markdown',
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true, 'files' => [], 'programs' => [], 'certifications' => [], ...$fields];
    }

    /**
     * An agreement as the API gives it: for everyone, holding a membership from a day, a signature counting a
     * year.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function agreement(array $fields = []): array
    {
        return self::text(['audience' => null, 'inMenu' => false, 'signing' => ['requiredFor' => ['membership'], 'holdsMembershipsFrom' => substr(A::MOMENT, 0, 10), 'signatureLifetimeDays' => 365, 'holding' => true], ...$fields]);
    }

    /** The document's page. */
    private static function page(): string
    {
        return '/admin/documents/'.A::id('page');
    }

    /**
     * What the page sends as it was drawn for a text: every group open, nothing changed.
     *
     * @param  array<string, string>  $fields  Fields to put in place of the defaults.
     * @return array<string, string>
     */
    private static function sent(array $fields = []): array
    {
        return ['title' => 'Sample shop rules', 'body' => self::BODY, 'bodyType' => 'text', 'audience' => 'goodStanding', 'inMenu' => '1',
            'signing' => '0', 'requiredForMembership' => '0', 'requiredForEvents' => '0', 'requiredForAccess' => '0', 'signaturesExpire' => 'no', 'signatureLifetimeDays' => '', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32), ...$fields];
    }

    /**
     * What an agreement's page sends as it was drawn: no title and no text, the tick on and its terms.
     *
     * @param  array<string, string>  $fields  Fields to put in place of the defaults.
     * @return array<string, string>
     */
    private static function sentAgreement(array $fields = []): array
    {
        return ['inMenu' => '0', 'signing' => '1', 'requiredForMembership' => '1', 'requiredForEvents' => '0', 'requiredForAccess' => '0', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '365', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32), ...$fields];
    }

    /**
     * The page, parsed.
     *
     * @param  string  $html  The page.
     */
    private static function dom(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /**
     * The element of a test id, which the page draws.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  Its test id.
     */
    private static function drawn(string $html, string $testid): Element
    {
        $element = self::dom($html)->querySelector('[data-testid="'.$testid.'"]');
        self::assertNotNull($element, 'The page draws '.$testid.'.');

        return $element;
    }

    /**
     * Assert which of the page's groups of fields are drawn disabled.
     *
     * @param  string  $html  The page.
     * @param  array<string, bool>  $disabled  Each group's test id, and whether it is disabled.
     */
    private static function assertGroups(string $html, array $disabled): void
    {
        foreach ($disabled as $testid => $off) {
            self::assertSame($off, self::drawn($html, $testid)->hasAttribute('disabled'), $testid.($off ? ' is drawn disabled.' : ' is open.'));
        }
    }

    /**
     * Every field of the page's form that it sends, by name, as the head's script reads them: each input's
     * value, a box or a choice only where it is ticked, each text area's text and each select's choice.
     *
     * @param  string  $html  The page.
     * @return list<array{string, string}>
     */
    private static function fieldsOf(string $html): array
    {
        $section = self::dom($html)->getElementById('documentDetailsSection');
        self::assertNotNull($section);
        $values = [];
        foreach ($section->querySelectorAll('input[name], textarea[name], select[name]') as $field) {
            $type = $field->getAttribute('type');
            if (($type === 'checkbox' || $type === 'radio') && ! $field->hasAttribute('checked')) {
                continue;
            }
            $values[] = [$field->getAttribute('name') ?? '', match ($field->tagName) {
                'TEXTAREA' => $field->textContent ?? '',
                'SELECT' => implode('/', array_map(static fn (Element $option): string => $option->getAttribute('value') ?? '', iterator_to_array($field->querySelectorAll('option[selected]')))),
                default => $field->getAttribute('value') ?? '',
            }];
        }

        return $values;
    }

    /**
     * The calls of one operation's path and method, by their bodies.
     *
     * @param  string  $method  The method.
     * @param  string  $suffix  The path after the document's.
     * @return list<array<string, mixed>|string|null>
     */
    private function bodies(string $method, string $suffix = ''): array
    {
        return array_column($this->api->callsTo($method, '/api/v1/documents/'.A::id('page').$suffix), 'body');
    }

    public function test_a_person_who_may_make_neither_signing_call_sees_the_terms_disabled_as_they_stand_and_a_group_posted_anyway_is_answered_as_disabled(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), self::sentAgreement(['signing' => '0', 'requiredForMembership' => '0', 'requiredForEvents' => '0', 'requiredForAccess' => '0', 'signaturesExpire' => 'no']))->assertRedirect(self::page());

        self::assertGroups($html, ['signingGroup' => true]);
        $this->assertSame(NoPermission::WORDS, trim(self::drawn($html, 'signingNoPermission')->textContent ?? ''));
        $this->assertTrue(self::dom($html)->getElementById('documentSigned')?->hasAttribute('checked'), 'It must be signed, as it stands.');
        $this->assertTrue(self::dom($html)->getElementById('documentSigning-requiredForMembership')?->hasAttribute('checked'), 'It holds a membership, as it stands.');
        $this->assertStringContainsString('value="365"', $html, 'The days a signature counts, as they stand.');
        $this->assertStringContainsString('data-testid="signingHolds"', $html, 'And from which day, as the card said.');
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page').'/signing'), 'A tick posted off is not read.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/signing'), 'Terms posted are not sent.');
        $this->assertSame(NoPermission::WORDS, session('admin.refusal.message'));
    }

    public function test_a_person_who_manages_agreements_and_not_documents_has_signing_open_and_the_rest_disabled_and_a_save_sends_signing_alone(): void
    {
        $this->signInHolding(self::AGREEMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/signing', 200, self::agreement(['etag' => self::SIGNED]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), array_diff_key(self::sent(['signing' => '1', 'requiredForMembership' => '1', 'requiredForEvents' => '0', 'requiredForAccess' => '0']), ['title' => true, 'body' => true, 'audience' => true, 'inMenu' => true]))->assertRedirect(self::page());

        self::assertGroups($html, ['signingGroup' => false, 'signingTick' => false, 'textGroup' => true, 'audienceGroup' => true, 'menuGroup' => true]);
        $this->assertFalse(self::drawn($html, 'save')->hasAttribute('disabled'), 'Save can be pressed.');
        $this->assertSame([['requiredFor' => ['membership'], 'signatureLifetimeDays' => null]], $this->bodies('PUT', '/signing'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'The title drawn disabled is not read.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'Who can read it and the menu drawn disabled are not read.');
        $this->assertSame('Document saved', session('admin.done'));
    }

    public function test_a_person_who_may_set_signing_and_not_clear_it_sees_the_tick_disabled_and_a_tick_posted_off_calls_nothing(): void
    {
        $this->signInHolding(self::SETS_SIGNING);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/signing', 200, self::agreement(['etag' => self::SIGNED]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), self::sentAgreement(['signing' => '0']))->assertRedirect(self::page());
        $off = session('admin.refusal.message');
        $this->patch(self::page(), array_diff_key(self::sentAgreement(['signatureLifetimeDays' => '30']), ['signing' => true]))->assertRedirect(self::page());

        self::assertGroups($html, ['signingGroup' => false, 'signingTick' => true]);
        $this->assertSame(NoPermission::WORDS, trim(self::drawn($html, 'signingTickNoPermission')->textContent ?? ''));
        $this->assertSame(NoPermission::WORDS, $off, 'A tick posted off by a person who may not clear it calls nothing, and is answered as its disabled control.');
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page').'/signing'));
        $this->assertSame([['requiredFor' => ['membership'], 'signatureLifetimeDays' => 30]], $this->bodies('PUT', '/signing'), 'The terms, open to them, are sent.');
    }

    public function test_a_person_who_manages_documents_and_not_agreements_has_the_fields_open_signing_disabled_and_a_save_sends_no_signing_call(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::text(['etag' => self::PUBLISHED, 'version' => 4]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), self::sent(['title' => 'Sample shop rules, again']))->assertRedirect(self::page());

        self::assertGroups($html, ['textGroup' => false, 'audienceGroup' => false, 'menuGroup' => false, 'signingGroup' => true]);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/signing'), 'Signing drawn disabled is not read.');
    }

    public function test_a_deleted_document_draws_every_field_and_save_disabled_and_no_press_but_the_way_back(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['retiredAt' => A::MOMENT]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        self::assertGroups($html, ['textGroup' => true, 'audienceGroup' => true, 'signingGroup' => true]);
        $this->assertStringContainsString('A deleted document is listed nowhere.', $html);
        InPlace::assertDisabledIn(InPlace::part($html, 'documentHead'), 'save', ShowDocument::DELETED);
        $this->assertStringNotContainsString('retirePage', $html, 'No Delete.');
        $this->assertStringNotContainsString('data-testid="addFile"', $html, 'No Add file.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'), 'Who can read it is not drawn to choose from, so its lists are not read.');
    }

    public function test_a_person_who_may_change_nothing_is_drawn_the_same_page_with_every_field_and_save_disabled(): void
    {
        $this->signInHolding(['messages.document.view']);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        self::assertGroups($html, ['textGroup' => true, 'descriptionGroup' => true, 'audienceGroup' => true, 'menuGroup' => true, 'signingGroup' => true]);
        InPlace::assertDisabledIn(InPlace::part($html, 'documentHead'), 'save');
        $this->assertStringNotContainsString('data-mh-document-editor', $html, 'A text the person may not write is drawn with no editor.');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentFiles'), 'addFile');
    }

    public function test_each_calls_refusal_stands_at_its_field(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page').'/signing', 409, A::refusal('documentInUse', "You can't turn off signing while Woodshop requires it. Take it off that area's requirements first."));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 400, A::refusal('invalidArgument', 'Give the document a title.', ['title' => 'Give it a title.']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 422, A::refusal('unknownReference', 'That role is not on record.', ['audience.recordId' => 'Choose another role.']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/signing', 400, A::refusal('invalidArgument', 'A signature counts for a year at most.', ['signatureLifetimeDays' => 'Give 366 days or fewer.']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());

        $this->patch(self::page(), self::sentAgreement(['signing' => '0']))->assertRedirect(self::page());
        $clear = (string) $this->get(self::page())->getContent();
        $this->patch(self::page(), self::sent(['title' => '']))->assertRedirect(self::page());
        $version = (string) $this->get(self::page())->getContent();
        $this->patch(self::page(), self::sent(['audience' => 'roleHolders', 'roleId' => A::id('steward')]))->assertRedirect(self::page());
        $change = (string) $this->get(self::page())->getContent();
        $this->patch(self::page(), self::sentAgreement(['signatureLifetimeDays' => '900']))->assertRedirect(self::page());
        $set = (string) $this->get(self::page())->getContent();

        $this->assertSame('true', self::dom($clear)->getElementById('documentSigned')?->getAttribute('aria-invalid'), 'Clear\'s refusal stands at the tick.');
        $this->assertStringContainsString('turn off signing while Woodshop requires it.', $clear);
        $this->assertFalse(self::dom($clear)->getElementById('documentSigned')?->hasAttribute('checked'), 'The tick comes back as it was sent.');
        $this->assertStringContainsString('Give it a title.', $version);
        $this->assertSame('true', self::dom($version)->querySelector('input[name="title"]')?->getAttribute('aria-invalid'), 'The version\'s refusal stands at the title.');
        $this->assertStringContainsString('Choose another role.', $change, 'The change\'s refusal stands at the role.');
        $this->assertStringContainsString('Give 366 days or fewer.', $set, 'Set\'s refusal stands at Days.');
        $this->assertSame('true', self::dom($set)->querySelector('input[name="signatureLifetimeDays"]')?->getAttribute('aria-invalid'));
    }

    public function test_the_calls_go_in_their_order_each_with_the_tag_the_one_before_answered(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page').'/signing', 200, self::text(['etag' => self::CLEARED, 'audience' => null, 'inMenu' => false]));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::CHANGED, 'audience' => null]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::text(['etag' => self::PUBLISHED, 'version' => 4]));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::CHANGED, 'audience' => null]));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/signing', 200, self::agreement(['etag' => self::SIGNED, 'version' => 4]));

        $this->patch(self::page(), self::sentAgreement(['signing' => '0', 'inMenu' => '1']))->assertRedirect(self::page());
        $first = session('admin.done');
        $this->patch(self::page(), self::sent(['body' => 'A new text.', 'audience' => 'everyone', 'signing' => '1']))->assertRedirect(self::page());

        $calls = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/documents/'.A::id('page')) && $call['method'] !== 'GET'));
        $this->assertSame([['DELETE', self::TAG], ['PATCH', self::CLEARED], ['POST', self::TAG], ['PATCH', self::PUBLISHED], ['PUT', self::CHANGED]],
            array_map(static fn (array $call): array => [$call['method'], $call['headers']['If-Match'] ?? null], $calls), 'Signing taken off first, a version, then who can read it, then signing put on last.');
        $this->assertSame('Document saved', $first);
        $this->assertSame('Document saved', session('admin.done'));
    }

    public function test_the_description_is_drawn_under_the_title_and_a_change_of_it_alone_is_sent_by_change_with_no_version(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['description' => 'What to do before you use any tool.']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['description' => 'What to do before you use any tool.']));
        $this->api->respond('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::CHANGED, 'description' => 'Read it before any tool.']));

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), self::sent(['description' => ' Read it before any tool. ']))->assertRedirect(self::page());

        $this->assertMatchesRegularExpression('#name="title".*name="description" value="What to do before you use any tool."#s', $html, 'Description stands under Title, holding the document\'s.');
        $this->assertSame([['description' => 'Read it before any tool.']], array_column($this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'body'), 'It alone is sent, without the spaces at its ends.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'A description writes no version.');
    }

    public function test_an_agreements_page_publishes_no_version_from_a_title_or_a_text_posted_to_it(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), self::sentAgreement(['title' => 'Posted by hand', 'body' => 'Posted by hand.']))->assertRedirect(self::page());

        $this->assertNull(self::dom($html)->querySelector('[data-testid="textGroup"]'), 'An agreement\'s text is no field of its page.');
        $this->assertStringContainsString('href="'.url(self::page().'/versions/new').'"', InPlace::part($html, ShowDocument::FORM_PART), 'Publish version N leads to its own page.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
        $this->assertSame('Nothing changed', session('admin.done'));
    }

    public function test_the_three_types_are_drawn_in_their_sections_with_the_heads_links(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['linkUrl' => 'https://example.org/guide', 'body' => '']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());

        $text = (string) $this->get(self::page())->assertOk()->getContent();
        $link = (string) $this->get(self::page())->assertOk()->getContent();
        $agreement = (string) $this->get(self::page())->assertOk()->getContent();

        foreach (['text' => $text, 'agreement' => $agreement] as $type => $html) {
            $this->assertSame(['#documentDetailsSection', '#documentFilesSection', '#documentVersions'], array_map(static fn (Element $a): string => $a->getAttribute('href') ?? '', iterator_to_array(self::dom($html)->querySelectorAll('[data-testid="sectionLinks"] a'))), 'A '.$type.' links to its three sections.');
            $this->assertStringContainsString('stacks-editor/app.bundle.js', $html, 'A '.$type.' loads the editor.');
        }
        $this->assertSame(['#documentDetailsSection', '#documentVersions'], array_map(static fn (Element $a): string => $a->getAttribute('href') ?? '', iterator_to_array(self::dom($link)->querySelectorAll('[data-testid="sectionLinks"] a'))));
        $this->assertStringNotContainsString('stacks-editor', $link, 'A link does not load the editor.');
        $this->assertNotNull(self::dom($link)->querySelector('input[name="linkUrl"][value="https://example.org/guide"]'), 'A link\'s web address is a field.');
        $this->assertNull(self::dom($link)->querySelector('[data-testid="documentSigning"]'), 'A link is never signed.');
        $this->assertSame('', trim(InPlace::part($link, 'documentFiles') === '<div id="documentFiles" data-mh-part=""></div>' ? '' : 'drawn'), 'A link\'s files part is drawn empty.');
        $this->assertNotNull(self::dom($agreement)->querySelector('[data-testid="audienceGroup"]'), 'Who can read an agreement is chosen as on any document.');
        $this->assertStringContainsString('No file yet.', InPlace::part($agreement, 'documentFiles'), 'An agreement holds files as any document does.');
        $this->assertNull(self::dom($text)->querySelector('#documentForm form, #documentForm [data-testid="confirmAction"]'), 'No form stands inside the page\'s form.');
    }

    public function test_the_lists_who_can_read_it_is_chosen_from_are_read_in_a_round_after_the_document_only_where_it_is_drawn_to_choose_from(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        $this->get(self::page())->assertOk()->assertSee('Sample steward');
        $chosen = count($this->api->callsTo('GET', '/api/v1/roles'));
        $this->get(self::page())->assertOk();

        $this->assertSame(1, $chosen, 'Who can read a text is drawn to choose from, so its lists are read.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/roles'), 'Who can read it, drawn disabled, names the one it is for, so nothing more is read.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/plans'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/certifications'));
    }

    public function test_the_old_edit_and_signing_addresses_are_gone(): void
    {
        $this->signInHolding(self::BOTH);

        $this->get(self::page().'/edit')->assertNotFound();
        $this->get(self::page().'/signing')->assertNotFound();
        $this->put(self::page().'/signing', ['etag' => self::TAG])->assertStatus(405);
        $this->delete(self::page().'/signing', ['etag' => self::TAG])->assertStatus(405);
    }

    public function test_a_files_press_names_its_own_parts_and_not_the_forms(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['files' => [['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 1500, 'putAt' => A::MOMENT]]]));

        $files = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), 'documentFiles');

        $this->assertSame(ShowDocument::FILES, self::drawn($files, 'addFile')->getAttribute('data-mh-target'), 'Add file names its own parts.');
        $this->assertStringContainsString('data-mh-target="'.ShowDocument::FILES.'"', $files, 'Remove names its own parts.');
        $this->assertStringNotContainsString(ShowDocument::FORM_PART, ShowDocument::FILES, 'Neither names the part that holds the form.');
        $this->assertStringContainsString(ShowDocument::FORM_PART, ShowDocument::DETAILS, 'Save and Discard redraw the form.');
    }

    public function test_a_file_added_by_another_leaves_every_field_drawn_as_it_was_and_gives_the_page_the_new_tag(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $file = ['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 1500, 'putAt' => A::MOMENT];
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::FILED, 'version' => 4, 'files' => [$file]]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::CHANGED, 'title' => 'Renamed by another']));

        $before = (string) $this->get(self::page())->assertOk()->getContent();
        $after = (string) $this->get(self::page(), InPlace::read(ShowDocument::FILES))->assertOk()->getContent();
        $renamed = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertSame(self::fieldsOf($before), self::fieldsOf($after), 'Every field the form sends is drawn as it was: the script would take the new tag.');
        $this->assertSame(self::FILED, self::dom($after)->querySelector('#documentForm input[name="etag"]')?->getAttribute('value'), 'The page read again carries the document\'s new tag.');
        $this->assertNotSame(self::fieldsOf($before), self::fieldsOf($renamed), 'A title changed by another is drawn otherwise: the script would renew nothing.');
    }

    public function test_a_save_with_the_new_tag_goes_through_and_one_with_the_tag_from_before_the_file_is_refused_with_what_was_typed_kept(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::FILED]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::text(['etag' => self::PUBLISHED, 'version' => 5, 'title' => 'Typed']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::FILED]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['etag' => self::FILED]));

        $this->patch(self::page(), self::sent(['title' => 'Typed', 'etag' => self::FILED]))->assertRedirect(self::page());
        $saved = session('admin.done');
        $this->patch(self::page(), self::sent(['title' => 'Typed again', 'etag' => self::TAG]))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->getContent();

        $this->assertSame('Document saved', $saved);
        $this->assertSame([self::FILED, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')));
        $this->assertNotNull(self::dom($html)->querySelector('input[name="title"][value="Typed again"]'), 'What was typed is kept.');
        $this->assertSame(self::TAG, self::dom($html)->querySelector('#documentForm input[name="etag"]')?->getAttribute('value'), 'With the tag it was sent with.');
        $this->assertNotNull(self::dom($html)->querySelector('[data-testid="openCurrentVersion"]'));
    }

    public function test_ticking_must_be_signed_refused_by_the_server_is_refused_at_the_tick_and_nothing_is_saved(): void
    {
        $this->signInHolding(self::BOTH);
        $words = 'This document is deleted, so it is changed no more.';
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['audience' => null]));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/signing', 409, A::refusal('documentRetired', $words));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['audience' => null]));

        $this->patch(self::page(), self::sent(['audience' => 'everyone', 'signing' => '1']))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->getContent();

        $this->assertSame('true', self::dom($html)->getElementById('documentSigned')?->getAttribute('aria-invalid'));
        $this->assertStringContainsString($words, $html);
        $this->assertNull(self::dom($html)->querySelector('[data-testid="othersSaved"]'), 'Nothing was saved.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
    }

    public function test_the_forms_tag_key_and_token_stand_outside_every_section_and_the_files_card_carries_the_list_the_editor_reads(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['files' => [['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 1500, 'putAt' => A::MOMENT]]]));

        $dom = self::dom((string) $this->get(self::page())->assertOk()->getContent());
        $form = $dom->getElementById('documentForm');
        $this->assertNotNull($form);

        foreach (['etag', 'idempotencyKey', '_token', '_method'] as $name) {
            $field = $form->querySelector('input[name="'.$name.'"]');
            $this->assertNotNull($field, 'The form carries '.$name.'.');
            $this->assertNull($field->closest('[data-mh-record-section]'), $name.' stands outside every section.');
        }
        $listed = json_decode($dom->getElementById('documentFiles')?->getAttribute('data-mh-document-files') ?? '', true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => A::id('mapFile'), 'name' => 'map.png', 'picture' => true, 'address' => '/admin/documents/'.A::id('page').'/files/'.A::id('mapFile')]], $listed);
        $this->assertSame('documentFiles', $dom->querySelector('textarea[name="body"]')?->getAttribute('data-mh-document-files-from'));
        $this->assertTrue($dom->querySelector('[data-mh-record-head]')?->hasAttribute('data-mh-record-renews'), 'The head takes the new tag after a file\'s press.');
    }

    public function test_a_text_not_open_to_the_person_or_deleted_is_drawn_as_members_read_it(): void
    {
        $this->signInHolding(self::AGREEMENTS);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::text(['retiredAt' => A::MOMENT]));

        $reader = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowDocument::FORM_PART);
        $deleted = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowDocument::FORM_PART);

        foreach (['a person who may not publish it' => $reader, 'a deleted document' => $deleted] as $who => $html) {
            $this->assertStringContainsString('<h3 class="mt-3">Before you start</h3>', $html, 'The text is drawn as members read it, for '.$who.'.');
            $this->assertNull(self::dom($html)->querySelector('textarea[name="body"]'), 'No text area, for '.$who.'.');
            $this->assertTrue(self::dom($html)->querySelector('input[name="title"]')?->closest('fieldset')?->hasAttribute('disabled'), 'The title is drawn disabled, for '.$who.'.');
        }
    }

    public function test_preview_redraws_a_part_of_its_own_and_leaves_the_form_and_the_head(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->patch(self::page(), self::sent(['body' => "# Typed\n", 'preview' => '1']))->assertRedirect(self::page());
        $previewed = (string) $this->get(self::page(), InPlace::read('documentPreview'))->assertOk()->getContent();

        $this->assertSame('documentPreview', self::drawn($html, 'preview')->getAttribute('data-mh-target'), 'Preview names its own part alone.');
        $this->assertNotNull(self::dom($html)->getElementById('documentPreview')?->closest('#documentForm'), 'The part stands in the form.');
        $this->assertStringContainsString('<h3 class="mt-3">Typed</h3>', InPlace::part($previewed, 'documentPreview'), 'The part draws the text as members will read it.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'Nothing is saved.');
    }

    public function test_preview_only_shows_so_it_goes_without_the_key_and_save_after_it_sends_the_unspent_key_once(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::text());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::text(['etag' => self::PUBLISHED, 'version' => 4]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $key = (string) self::dom($html)->querySelector('#documentForm input[name="idempotencyKey"]')?->getAttribute('value');
        $previewSent = self::sent(['body' => "# Typed\n", 'preview' => '1']);
        unset($previewSent['idempotencyKey']);
        $this->patch(self::page(), $previewSent)->assertRedirect(self::page());
        $previewed = InPlace::part((string) $this->get(self::page(), InPlace::read('documentPreview'))->assertOk()->getContent(), 'documentPreview');
        $writesAfterPreview = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->patch(self::page(), self::sent(['body' => "# Typed\n", 'idempotencyKey' => $key]))->assertRedirect(self::page());

        $this->assertTrue(self::drawn($html, 'preview')->hasAttribute('data-mh-shows-only'), 'Preview is marked as a press that only shows.');
        $this->assertFalse(self::drawn($html, 'save')->hasAttribute('data-mh-shows-only'), 'Save is not.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        $this->assertSame([], $writesAfterPreview, 'A Preview sent without the key is answered and calls nothing that takes one.');
        $this->assertStringContainsString('<h3 class="mt-3">Typed</h3>', $previewed);
        $this->assertStringNotContainsString('idempotencyKey', $previewed, 'What Preview draws holds no key, so the form keeps the one it was drawn with.');
        $sent = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions');
        $this->assertCount(1, $sent, 'Save after Preview publishes once.');
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key'] ?? null, 'It sends the key the page was drawn with, which Preview left unspent.');
    }

    public function test_a_save_with_nothing_to_send_over_a_tag_the_document_no_longer_has_is_refused_as_changed_with_what_was_typed_kept(): void
    {
        $this->signInHolding(self::DOCUMENTS);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement(['etag' => self::SIGNED]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement(['etag' => self::SIGNED]));

        $this->patch(self::page(), self::sent(['title' => 'Typed before it became an agreement', 'audience' => 'everyone']))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->getContent();

        $this->assertNull(session('admin.done'), 'It is not answered as no change.');
        $this->assertStringContainsString(e(ChangeDocument::CHANGED_SINCE), $html);
        $this->assertNotNull(self::dom($html)->querySelector('[data-testid="openCurrentVersion"]'));
        $this->assertNotNull(self::dom($html)->querySelector('[data-testid="typedKept"]'), 'The page says what was typed is kept and what to do.');
        $this->assertSame(self::TAG, self::dom($html)->querySelector('#documentForm input[name="etag"]')?->getAttribute('value'), 'The form keeps the tag it was sent with.');
    }

    public function test_publish_versions_preview_keeps_whether_everyone_signs_again_and_by_which_day(): void
    {
        $this->signInHolding(self::BOTH);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::agreement());
        $day = substr(A::MOMENT, 0, 10);

        $this->post(self::page().'/versions', ['bodyType' => 'text', 'title' => 'Sample shop rules', 'body' => "Read it twice.\n", 'signAgain' => 'yes', 'signAgainBy' => $day,
            'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32), 'preview' => '1'])->assertRedirect(self::page().'/versions/new');
        $html = (string) $this->get(self::page().'/versions/new')->assertOk()->getContent();

        $this->assertTrue(self::dom($html)->querySelector('input[name="signAgain"]')?->hasAttribute('checked'), 'The tick comes back.');
        $this->assertSame($day, self::dom($html)->querySelector('input[name="signAgainBy"]')?->getAttribute('value'), 'Its day comes back.');
        $this->assertNotNull(self::dom($html)->querySelector('[data-testid="pagePreview"]'));
        $this->assertTrue(self::dom($html)->querySelector('[data-mh-record-head]')?->hasAttribute('data-mh-record-changed'), 'The head holds changes, so leaving asks.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_only_a_documents_page_a_places_page_a_sessions_page_and_an_items_page_renew_the_forms_tag_after_a_press(): void
    {
        $views = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with((string) $file, '.blade.php') && preg_match('#<x-record-head\b(?:(?!<x-).)*?\srenews[\s>]#s', (string) file_get_contents((string) $file)) === 1) {
                $views[] = substr((string) $file, strlen(resource_path('views')) + 1);
            }
        }

        sort($views);
        $this->assertSame(['admin/documents/show.blade.php', 'admin/places/show.blade.php', 'admin/sessions/show.blade.php', 'admin/store/show.blade.php'], $views, 'The program\'s and the person\'s pages, and every other, keep the tag their form was drawn with.');
    }
}
