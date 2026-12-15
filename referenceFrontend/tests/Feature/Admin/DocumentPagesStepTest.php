<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Documents\ListDocuments;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The documents' pages under the record head (docs/design.md ADM-1, CNT-1, CNT-4, CNT-7, AGR-1, D317): a
 * document's page opened from the list steps through it, asking readDocumentNeighbors with the list's filter
 * once the document is given, and keeps the list's address on every link and form that comes back to it; one
 * opened directly offers Back alone, to Documents. A version's page steps through the document's versions by
 * their numbers, with no read of neighbors. New document and Publish version are pages of their own, each with Back alone and its button, which is drawn disabled with why where the
 * person may not press it, and a refusal comes back with what was typed and the head marked as changed.
 */
final class DocumentPagesStepTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page reads the three lists Who can read it is chosen from: empty here.
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
    }

    /** What an admin who manages documents holds. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create'];

    /** The document's version tag. */
    private const string TAG = '"rfc7b2ede966456b3d0dbb0385a735411"';

    /**
     * A document as the API gives it, at version 3.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => self::TAG, 'title' => 'Sample shop rules', 'description' => '', 'body' => "Read it.\n", 'bodyFormat' => 'markdown', 'linkUrl' => null, 'pdf' => null,
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'audienceInUse' => true, 'files' => [], 'programs' => [], 'certifications' => [], 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], ...$fields];
    }

    /**
     * A version of the document.
     *
     * @param  int  $number  Its number.
     * @return array<string, mixed>
     */
    private static function version(int $number): array
    {
        return ['etag' => '"r6e1d2f3a4b5c6d7e8f9a0b1c2d3e4f5a"', 'documentId' => A::id('page'), 'number' => $number, 'title' => 'Sample shop rules', 'body' => "Read it.\n", 'bodyFormat' => 'markdown', 'linkUrl' => null, 'pdf' => null,
            'files' => [], 'madeByPersonId' => null, 'madeByIntegrationKey' => null, 'signAgainBy' => null, 'createdAt' => A::MOMENT];
    }

    /** The document's page. */
    private static function page(): string
    {
        return '/admin/documents/'.A::id('page');
    }

    /** Answer the three lists Who can read it chooses from, empty. */
    private function answerChoices(): void
    {
        foreach (['/api/v1/plans', '/api/v1/roles', '/api/v1/certifications'] as $list) {
            $this->api->fallback('GET', $list, 200, A::list([]));
        }
    }

    public function test_a_document_opened_from_the_list_steps_through_it_and_keeps_its_address_and_one_opened_directly_goes_back_to_documents(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([self::version(1)]));
        $path = '/api/v1/documents/'.A::id('page').'/neighbors';
        $this->api->respond('GET', $path, 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"', 'previous' => null,
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Sample tool notes'],
            'place' => 1, 'totalSize' => 4, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/documents?signing=true';
        $kept = ListUrl::FIELD.'='.rawurlencode($from);

        $html = (string) $this->get(self::page().'?'.$kept)->assertOk()->getContent();
        $direct = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertSame([['signing' => 'true']], array_column($this->api->callsTo('GET', $path), 'query'), 'The neighbors are asked with the list\'s filter; a page opened directly asks nothing.');
        $steps = InPlace::part($html, 'documentHead');
        $this->assertStringContainsString('href="'.e($from).'" title="Back to the list" data-testid="back"', $steps);
        $this->assertStringContainsString('href="http://localhost/admin/documents/'.A::id('after').'?'.$kept.'" rel="next"', $steps);
        $this->assertStringContainsString('Next result: Sample tool notes', $steps);
        $this->assertStringContainsString('data-testid="place">1 of 4</span>', $steps);
        foreach (['/versions/1', '/files/new'] as $link) {
            $this->assertStringContainsString('href="'.url(self::page().$link).'?'.$kept.'"', $html, "{$link} keeps the list's address.");
        }
        $this->assertStringContainsString('action="'.url(self::page()).'?'.$kept.'"', $html, 'Delete and the page\'s form keep the list\'s address.');
        $this->assertStringContainsString('data-mh-target="'.ShowDocument::DETAILS.'" data-testid="documentForm"', $html, 'Save redraws the page in place.');
        $alone = InPlace::part($direct, 'documentHead');
        $this->assertStringContainsString('href="http://localhost/admin/documents" title="Back to Documents" data-testid="back"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_a_version_steps_by_its_number_from_the_first_to_the_latest_and_back_to_the_versions(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions/1', 200, self::version(1));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions/3', 200, self::version(3));
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/documents');

        $first = InPlace::part((string) $this->get(self::page().'/versions/1?'.$kept)->assertOk()->getContent(), 'versionHead');
        $latest = InPlace::part((string) $this->get(self::page().'/versions/3')->assertOk()->getContent(), 'versionHead');

        $this->assertStringContainsString('title="Previous result" data-testid="previous"><', $first, 'Version 1 has no version before it.');
        $this->assertStringContainsString('href="'.url(self::page().'/versions/2').'?'.$kept.'" rel="next"', $first);
        $this->assertStringContainsString('href="'.url(self::page()).'?'.$kept.'#documentVersions" title="Back to Versions"', $first);
        $this->assertStringContainsString('data-testid="place">1 of 3</span>', $first);
        $this->assertStringContainsString('href="'.url(self::page().'/versions/2').'" rel="prev"', $latest);
        $this->assertStringContainsString('title="Next result" data-testid="next"><', $latest, 'The latest has no version after it.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page').'/neighbors'), 'No neighbors are read.');
    }

    public function test_new_document_is_a_page_whose_create_is_disabled_for_a_person_who_manages_agreements_alone_and_whose_refusal_keeps_what_was_typed(): void
    {
        $this->signInHolding(['messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $this->answerChoices();

        $refusedPerson = (string) $this->get('/admin/documents/new')->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($refusedPerson, 'documentHead'), 'save', ListDocuments::AGREEMENTS_ONLY);

        $this->signInHolding(self::MANAGER);
        $this->api->respond('POST', '/api/v1/documents', 400, A::refusal('invalidArgument', 'That audience names nothing on record.'));
        $this->post('/admin/documents', ['bodyType' => 'text', 'title' => 'Typed title', 'body' => 'Typed text.', 'audience' => 'everyone', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect('/admin/documents/new');
        $again = (string) $this->get('/admin/documents/new')->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-record-changed', $again, 'The head is marked as holding changes.');
        $this->assertStringContainsString('value="Typed title"', $again);
        $this->assertStringContainsString('That audience names nothing on record.', $again);
        $this->assertStringContainsString("data-testid=\"documentBody\">\nTyped text.</textarea>", $again);
    }

    public function test_a_text_has_no_publish_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->get(self::page().'/versions/new')->assertRedirect(self::page());
    }

    public function test_publish_version_draws_its_button_disabled_where_the_document_says_the_person_may_not_publish(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => null, 'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false],
            'yours' => ['mayChange' => true, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        $html = (string) $this->get(self::page().'/versions/new')->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'publishHead'), 'save', NoPermission::WORDS);
    }
}
