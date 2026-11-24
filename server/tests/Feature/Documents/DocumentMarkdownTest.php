<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentVersions;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementText;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A document's text written in Markdown (docs/design.md CNT-7, SEC-19): every new version of a text is kept as
 * `markdown`, exactly as typed, under the same checks of length and characters as before; a version kept with the
 * marks is answered with them still, and a change of the document's files alone keeps them, so nothing published
 * is drawn otherwise than it was. The contract defines Markdown once, on a document's body, and an announcement's
 * body keeps its marks.
 */
final class DocumentMarkdownTest extends DocumentsTestCase
{
    /** A text that holds what Markdown draws and what it shows as typed, markup and code among it. */
    private const string TEXT = "# Before you start\n\nRead **all** of it,\nand ask.\n\n1. Wear glasses\n2. Tie hair back\n\n> Fire can start in seconds.\n\n<script>alert(1)</script> `code` and a table | here |\n";

    public function test_a_new_text_and_every_version_after_it_are_kept_as_markdown_exactly_as_typed(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);

        $made = $this->create(['title' => 'Markdown rules', 'body' => self::TEXT, 'audience' => null], $as)->assertStatus(201)
            ->assertJsonPath('bodyFormat', 'markdown')->assertJsonPath('body', self::TEXT);
        $path = '/api/v1/documents/'.$made->json('id');
        $this->publish($path, ['title' => 'Markdown rules', 'body' => self::TEXT."\nOne line more.\n"], $as)->assertStatus(201)->assertJsonPath('bodyFormat', 'markdown');

        $this->callOperation('GET', $path.'/versions/1', headers: $as)->assertStatus(200)->assertJsonPath('bodyFormat', 'markdown')->assertJsonPath('body', self::TEXT);
        $this->assertSame(DocumentBodyFormat::Markdown, $this->current($this->stored(Document::class)->where('public_id', $made->json('id'))->sole())->body_format);
    }

    public function test_a_version_kept_with_the_marks_is_answered_with_them_and_a_change_of_files_alone_keeps_them(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $document = $this->documents->document();
        // A version kept with the marks, as one published before a text was written in Markdown, which no operation writes now.
        $versions = $this->app->make(DocumentVersions::class);
        DB::transaction(static fn (): DocumentVersion => $versions->write($document, new DocumentWriting('Older rules', "# Older\n\n- One *mark*\n"), 2, ActedBy::system(), [], null, null, DocumentBodyFormat::Marks));
        $path = '/api/v1/documents/'.$document->public_id;

        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('bodyFormat', 'marks');
        $this->putFile($path.'/fileNames/plan.png', $this->picture(), $this->withTagOf($path, $as))->assertStatus(200);
        $this->callOperation('GET', $path.'/versions/3', headers: $as)->assertStatus(200)->assertJsonPath('bodyFormat', 'marks')->assertJsonPath('body', "# Older\n\n- One *mark*\n");

        $this->publish($path, ['title' => $this->current($document)->title, 'body' => "# Newer\n\n- One **mark**\n"], $as)->assertStatus(201)->assertJsonPath('version', 4)->assertJsonPath('bodyFormat', 'markdown');
        $this->callOperation('GET', $path.'/versions/2', headers: $as)->assertStatus(200)->assertJsonPath('bodyFormat', 'marks');
    }

    public function test_a_body_in_markdown_is_held_to_the_same_length_and_characters(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $longest = str_repeat("**Bold** and *this*.\n", intdiv(DocumentText::BODY_MAX, 21)).str_repeat('x', DocumentText::BODY_MAX % 21);
        $before = DB::table('documents')->count();

        $this->create(['title' => 'Too long', 'body' => $longest.'x', 'audience' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->create(['title' => 'A bell', 'body' => "**Bell** \x07 rings.", 'audience' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->create(['title' => 'Turned', 'body' => "*Pay* \u{202E}fdp.exe", 'audience' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->assertSame($before, DB::table('documents')->count(), 'Nothing refused is written.');

        $this->create(['title' => 'Longest', 'body' => $longest, 'audience' => null], $as)->assertStatus(201)->assertJsonPath('bodyFormat', 'markdown');
    }

    public function test_the_contract_defines_markdown_on_a_document_and_an_announcement_keeps_its_marks(): void
    {
        $schemas = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, 512, JSON_THROW_ON_ERROR)['components']['schemas'];

        $this->assertStringStartsWith(DocumentText::MARKDOWN, $schemas['createDocumentRequest']['properties']['body']['description']);
        $this->assertSame(DocumentText::MARKDOWN, $schemas['createCertificationDocumentRequest']['properties']['body']['description']);
        $this->assertSame(AnnouncementText::MARKS, $schemas['postAnnouncementRequest']['properties']['body']['description']);
        $this->assertStringNotContainsString('Markdown', AnnouncementText::MARKS);
    }

    /**
     * Make a document through the operation, under an idempotency key of its own.
     *
     * @param  array<string, mixed>  $body  The document.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function create(array $body, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/documents', $body, [...$headers, 'Idempotency-Key' => 'markdown-'.bin2hex(random_bytes(8))]);
    }
}
