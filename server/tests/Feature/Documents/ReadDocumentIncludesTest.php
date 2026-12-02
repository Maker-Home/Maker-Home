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
 * versions, as listDocumentVersions gives it, which goes on from its cursor. Its list is public and refuses in its own
 * code a caller who may not read the versions of a document that need not be signed; such a caller is given it in
 * nothing, as the list refuses them, while anyone is given an agreement's. A call without `include` carries none of
 * the three fields, and an answer with them is not stored.
 */
final class ReadDocumentIncludesTest extends DocumentsTestCase
{
    public function test_a_caller_who_reads_every_document_is_given_its_versions_as_the_lists_first_page(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), "The first words.\n");
        $this->publish('/api/v1/documents/'.$document->public_id, ['title' => $this->current($document)->title, 'body' => "The second words.\n"], $as)->assertStatus(201);

        $plain = $this->read($document, $as)->assertStatus(200);
        $answer = $this->read($document, $as, 'versions')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions?returnTotalSize=true&limit=50', headers: $as)->assertStatus(200);

        $this->assertSame(['versions'], $answer->json('includable'));
        $this->assertSame([], $answer->json('includeWaiting'));
        $this->assertCount(2, (array) $answer->json('included.versions.items'));
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$answer->json('included.versions.items'), $answer->json('included.versions.nextCursor'), $answer->json('included.versions.totalSize')], 'The versions are their list\'s first page, with its total.');
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame('no-store', $answer->headers->get('Cache-Control'));
    }

    public function test_a_member_the_list_refuses_is_given_them_in_nothing_and_anyone_is_given_an_agreements(): void
    {
        $document = $this->documents->document();
        $agreement = $this->documents->agreement();
        [, $member] = $this->signedIn();

        $refused = $this->read($document, $member, 'versions')->assertStatus(200);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $signed = $this->read($agreement, [], 'versions')->assertStatus(200);

        $this->assertSame([[], [], []], [$refused->json('includable'), (array) $refused->json('included'), $refused->json('includeWaiting')], 'Refused the list, the member is given the include in nothing.');
        $this->assertSame(['versions'], $signed->json('includable'));
        $this->assertNotSame([], (array) $signed->json('included.versions.items'), 'A visitor reads an agreement\'s versions.');
    }

    public function test_a_name_the_document_does_not_declare_is_malformed(): void
    {
        $this->read($this->documents->agreement(), [], 'messages')->assertStatus(400)->assertJsonPath('error.code', 'malformed');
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
