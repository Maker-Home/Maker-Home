<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The read of a document takes `include=versions` (docs/design.md API-25, R577, CNT-4, AGR-1): the first page of its
 * versions, as listDocumentVersions gives it, which goes on from its cursor. Its list is public and gives a
 * document's versions to whoever may read the document now, so whoever reads the document is given them. A call
 * without `include` carries none of the three fields, and an answer with them is not stored.
 */
final class ReadDocumentIncludesTest extends DocumentsTestCase
{
    public function test_a_caller_who_reads_every_document_is_given_its_versions_as_the_lists_first_page(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), "The first words.\n");
        $this->publish('/api/v1/documents/'.$document->public_id, ['title' => $this->current($document)->title, 'body' => "The second words.\n"], $as)->assertStatus(201);

        $plain = $this->read($document, $as)->assertStatus(200);
        $response = $this->read($document, $as, 'versions')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions?returnTotalSize=true&limit=50', headers: $as)->assertStatus(200);

        $this->assertSame(['versions'], $response->json('includable'));
        $this->assertSame([], $response->json('includeWaiting'));
        $this->assertCount(2, (array) $response->json('included.versions.items'));
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$response->json('included.versions.items'), $response->json('included.versions.nextCursor'), $response->json('included.versions.totalSize')], 'The versions are their list\'s first page, with its total.');
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_whoever_reads_a_document_is_given_its_versions_a_visitor_included(): void
    {
        $document = $this->documents->document();
        $agreement = $this->documents->agreement();
        [, $member] = $this->signedIn();

        $read = $this->read($document, $member, 'versions')->assertStatus(200);
        $signed = $this->read($agreement, [], 'versions')->assertStatus(200);

        $this->assertSame(['versions'], $read->json('includable'));
        $this->assertNotSame([], (array) $read->json('included.versions.items'), 'A member reads the versions of a document for everyone.');
        $this->assertSame(['versions'], $signed->json('includable'));
        $this->assertNotSame([], (array) $signed->json('included.versions.items'), 'A visitor reads the versions of an agreement for everyone.');
    }

    public function test_a_name_the_document_does_not_declare_is_malformed(): void
    {
        $this->read($this->documents->agreement(), [], 'messages')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    /**
     * Read a document, with `include` where it is given.
     *
     * @param  Document  $document  The document.
     * @param  array<string, string>  $headers  Who calls; none for a visitor.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Document $document, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.($include === null ? '' : '?include='.$include), headers: $headers);
    }
}
