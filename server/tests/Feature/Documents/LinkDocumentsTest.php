<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Services\Courses\CourseInstructors;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\WebAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A document that is a link (docs/design.md CNT-7): a title and a web address, made and published by whoever
 * manages documents as any document is; the address read as a browser reads it and kept as the browser writes it;
 * a link stays a link in every version, is never signed, holds no file and is never a requirement; its address
 * answered on a summary only to a caller who may read it. No instructor of a course changes the course's documents.
 */
final class LinkDocumentsTest extends AttachedDocumentsTestCase
{
    /** The title the tests give a link, in words no sample uses. */
    private const string TITLE = 'Quarry lathe manual';

    public function test_a_link_is_made_and_published_as_a_title_and_an_address_kept_as_the_browser_writes_it(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);

        $made = $this->createLink(['title' => self::TITLE, 'linkAddress' => 'HTTPS://Quarry.EXAMPLE/lathe manual.pdf', 'audience' => null], $as)->assertStatus(201)
            ->assertJsonPath('linkAddress', 'https://quarry.example/lathe%20manual.pdf')->assertJsonPath('bodyFormat', 'link')->assertJsonPath('body', '')->assertJsonPath('files', []);
        $document = $this->stored(Document::class)->where('public_id', $made->json('id'))->sole();
        $path = self::pathOf($document);

        $this->publish($path, ['title' => self::TITLE, 'linkAddress' => 'https://quarry.example/lathe-v2.pdf'], $as)->assertStatus(201)
            ->assertJsonPath('version', 2)->assertJsonPath('linkAddress', 'https://quarry.example/lathe-v2.pdf');
        $this->publish($path, ['title' => self::TITLE, 'linkAddress' => 'https://QUARRY.example/lathe-v2.pdf'], $as)->assertStatus(201)->assertJsonPath('version', 2);

        $this->callOperation('GET', $path.'/versions/1', headers: $as)->assertStatus(200)
            ->assertJsonPath('bodyFormat', 'link')->assertJsonPath('linkAddress', 'https://quarry.example/lathe%20manual.pdf');
        $this->assertSame([2, DocumentBodyFormat::Link, '', 'https://quarry.example/lathe-v2.pdf'], [$this->current($document)->number, $this->current($document)->body_format, $this->current($document)->body, $this->current($document)->link_address]);
        $this->assertContains('https://quarry.example/lathe-v2.pdf', array_column((array) $this->callOperation('GET', '/api/v1/documents?limit=200', headers: $as)->json('items'), 'linkAddress'), 'A row of the list carries the address.');
    }

    public function test_an_address_a_browser_reads_otherwise_than_it_looks_is_kept_as_the_browser_reads_it_and_one_that_is_not_http_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);

        $this->createLink(['title' => self::TITLE, 'linkAddress' => 'https://quarry.example\\@other.example/', 'audience' => null], $as)->assertStatus(201)
            ->assertJsonPath('linkAddress', 'https://quarry.example/@other.example/');

        $refused = [
            'a script' => 'javascript:alert(1)',
            'a file transfer' => 'ftp://quarry.example/manual.pdf',
            'a user name' => 'https://someone@quarry.example/',
            'a password' => 'https://someone:secret@quarry.example/',
            'no host' => 'http:',
            'not an address' => 'the lathe manual',
            'too long' => 'https://quarry.example/'.str_repeat('a', WebAddress::MAX),
        ];
        $before = DB::table('document_versions')->where('title', self::TITLE)->count();
        foreach ($refused as $what => $address) {
            $response = $this->createLink(['title' => self::TITLE, 'linkAddress' => $address, 'audience' => null], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertNotNull($response->json('error.fields.linkAddress'), $what);
        }
        $both = $this->createLink(['title' => self::TITLE, 'body' => 'Text.', 'linkAddress' => 'https://quarry.example/', 'audience' => null], $as)->assertStatus(400);
        $this->assertSame('Give the text or a web address, not both.', $both->json('error.fields.linkAddress'));
        $this->assertSame($before, DB::table('document_versions')->where('title', self::TITLE)->count(), 'Nothing refused is written.');
    }

    public function test_a_link_stays_a_link_and_no_other_document_takes_an_address(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $link = $this->link();
        $text = $this->procedure();

        $this->assertNotNull($this->publish(self::pathOf($link), ['title' => self::TITLE, 'body' => "Text.\n"], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->json('error.fields.body'));
        $this->assertNotNull($this->publish(self::pathOf($link), ['title' => self::TITLE, 'pdfBase64' => base64_encode('%PDF-1.7 lathe')], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->json('error.fields.pdfBase64'));
        $this->assertSame('Only a link takes a web address.', $this->publish(self::pathOf($text), ['title' => self::TITLE, 'linkAddress' => 'https://quarry.example/'], $as)->assertStatus(400)->json('error.fields.linkAddress'));

        $this->assertSame([1, 1], [$this->rowsOf('document_versions', $link->id), $this->rowsOf('document_versions', $text->id)]);
    }

    public function test_a_link_is_never_signed_and_holds_no_file(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $link = $this->link();

        $this->setSigning($link, ['holdsMemberships' => false, 'signatureLifetimeDays' => null], $as)->assertStatus(409)
            ->assertJsonPath('error.code', 'documentIsLink')->assertJsonPath('error.message', 'A link can\'t be signed.');
        $this->putFile(self::pathOf($link).'/fileNames/manual.png', $this->picture(), $this->withTagOf(self::pathOf($link), $as))->assertStatus(409)
            ->assertJsonPath('error.code', 'documentIsLink')->assertJsonPath('error.message', 'You can\'t add a file to a link.');

        $this->assertFalse($this->stored(Document::class)->whereKey($link->id)->sole()->mustBeSigned());
        $this->assertSame([1, 0], [$this->rowsOf('document_versions', $link->id), $this->rowsOf('document_files', $link->id)]);
    }

    public function test_a_link_named_as_a_requirement_of_a_certification_or_of_an_area_is_unknown(): void
    {
        [, $as] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::CertificationsCertificationView]);
        $link = $this->link();
        $area = $this->newArea();

        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Refused '.$this->ids->next()->value, 'requirements' => [['type' => 'agreement', 'documentId' => $link->public_id]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/requirements', ['certifications' => [], 'requirements' => [['type' => 'agreement', 'documentId' => $link->public_id]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_summary_gives_a_links_address_only_to_a_caller_who_may_read_it(): void
    {
        $course = $this->course();
        $link = $this->link(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->carriedByCourse($course, [$link]);
        [, $manager] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        [, $reader] = $this->signedIn([Permission::EventsCourseView, Permission::MessagesDocumentView]);
        $path = '/api/v1/courses/'.$course->public_id;

        $this->callOperation('GET', $path, headers: $manager)->assertStatus(200)
            ->assertJsonPath('documents.0.id', $link->public_id)->assertJsonPath('documents.0.linkAddress', null);
        $this->callOperation('GET', $path, headers: $reader)->assertStatus(200)
            ->assertJsonPath('documents.0.id', $link->public_id)->assertJsonPath('documents.0.linkAddress', 'https://quarry.example/lathe.pdf');
    }

    public function test_an_instructor_of_a_course_is_refused_a_change_of_its_documents_and_the_list_stays(): void
    {
        $course = $this->course();
        $carried = $this->procedure();
        $this->carriedByCourse($course, [$carried]);
        $instructor = $this->withFactor();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $instructor));
        [, $admin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $path = '/api/v1/courses/'.$course->public_id;
        $tag = $this->withTagOf($path, $admin);

        $this->callOperation('PATCH', $path, ['documentIds' => [$this->link()->public_id]], [...$this->callers->signedIn($instructor)['headers'], 'If-Match' => $tag['If-Match']])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame([$carried->id], array_map(static fn (Document $document): int => $document->id, $this->app->make(AttachedDocuments::class)->ofCourses([$course->id])[$course->id] ?? []));
    }

    /**
     * Make a document through the operation, under an idempotency key of its own.
     *
     * @param  array<string, mixed>  $body  The document.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function createLink(array $body, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/documents', $body, [...$headers, 'Idempotency-Key' => 'link-'.$this->ids->next()->value]);
    }

    /**
     * A link of the test's own, made by the system.
     *
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     */
    private function link(?PeopleSetChoice $audience = null): Document
    {
        $made = $this->app->make(DocumentRepository::class)->create(DocumentWriting::link(self::TITLE, 'https://quarry.example/lathe.pdf'), $audience, false, ActedBy::system());
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }
}
