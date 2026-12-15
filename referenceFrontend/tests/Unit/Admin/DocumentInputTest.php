<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\ChangeDocumentRequestAudienceSet;
use App\ApiClient\CreateDocumentRequest;
use App\ApiClient\Document;
use App\ApiClient\DocumentAudience;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecord;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\StoredFileType;
use App\Http\Controllers\Admin\Documents\AddDocumentFile;
use App\Http\Controllers\Admin\Documents\DocumentInput;
use App\Http\Controllers\Admin\Documents\DocumentWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers;

/**
 * What the document forms send (docs/design.md CNT-1, CNT-3, CNT-7): the audience chosen as a set and the
 * record it names, a choice of one plan, role or certification with none named refused here, a new
 * document's tick for the menu, a version and an audience each sent only where it differs from the
 * document as it stands, the name a file is put at, and the words the screens say a document's facts in.
 */
final class DocumentInputTest extends TestCase
{
    /** A plan's id. */
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    /** A certification's id. */
    private const string CERTIFICATION = 'CertCertCertCertCert01';

    /**
     * A document as it stands.
     *
     * @param  ?array{set: string, record: ?array<string, mixed>}  $audience  Its audience; null for everyone.
     */
    private static function document(?array $audience): Document
    {
        return Document::fromArray(['id' => 'DocuDocuDocuDocuDocu01', 'etag' => '"rb8be42a0a4c3dedd6a1a8d41dc0ab582"', 'title' => 'Rules', 'description' => '', 'body' => "Line one.\nLine two.\n", 'audience' => $audience, 'inMenu' => true, 'signing' => null,
            'version' => 4, 'bodyFormat' => 'markdown', 'changedAt' => ContractAnswers::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'files' => []]);
    }

    /**
     * The form as a browser sends it.
     *
     * @param  array<string, string>  $fields  The fields.
     */
    private static function sent(array $fields): DocumentInput
    {
        return DocumentInput::fromRequest(Request::create('/admin/documents', 'POST', $fields));
    }

    public function test_a_new_document_sends_its_audience_as_a_set_and_the_record_it_names_and_its_tick(): void
    {
        $document = self::sent(['title' => 'Rules', 'body' => "One\r\nTwo", 'audience' => 'onPlan', 'planId' => self::PLAN, 'roleId' => 'ignored', 'inMenu' => '1'])->toCreate();

        $this->assertInstanceOf(CreateDocumentRequest::class, $document);
        $this->assertSame("One\nTwo", $document->body);
        $this->assertSame(ChangeDocumentRequestAudienceSet::OnPlan, $document->audience?->set);
        $this->assertSame(self::PLAN, $document->audience->recordId);
        $this->assertTrue($document->inMenu);

        $holders = self::sent(['title' => 'Lathe', 'body' => '', 'audience' => 'certificationHolders', 'certificationId' => self::CERTIFICATION, 'inMenu' => '0'])->toCreate();
        $this->assertInstanceOf(CreateDocumentRequest::class, $holders);
        $this->assertNotNull($holders->audience);
        $this->assertSame(['certificationHolders', self::CERTIFICATION], [$holders->audience->set->value, $holders->audience->recordId]);
        $this->assertFalse($holders->inMenu, 'The hidden "0" before the tick is sent where the tick is off.');

        $open = self::sent(['title' => 'Hours', 'body' => '', 'audience' => 'everyone'])->toCreate();
        $this->assertInstanceOf(CreateDocumentRequest::class, $open);
        $this->assertNull($open->audience);

        $members = self::sent(['title' => 'Hours', 'body' => '', 'audience' => 'goodStanding', 'planId' => self::PLAN])->toCreate();
        $this->assertInstanceOf(CreateDocumentRequest::class, $members);
        $this->assertSame(Omitted::Field, $members->audience?->recordId, 'A set that names no record sends none.');
    }

    public function test_a_plan_role_or_certification_chosen_with_none_named_or_no_audience_is_refused_on_its_field(): void
    {
        $plan = self::sent(['title' => 'Rules', 'audience' => 'onPlan'])->toCreate();
        $role = self::sent(['title' => 'Rules', 'audience' => 'roleHolders'])->toCreate();
        $certification = self::sent(['title' => 'Rules', 'audience' => 'certificationHolders'])->toCreate();
        $none = self::sent(['title' => 'Rules'])->toCreate();

        $this->assertInstanceOf(ShownRefusal::class, $plan);
        $this->assertSame(['audience.recordId' => 'Choose a plan.'], $plan->fields);
        $this->assertInstanceOf(ShownRefusal::class, $role);
        $this->assertSame(['audience.recordId' => 'Choose a role.'], $role->fields);
        $this->assertInstanceOf(ShownRefusal::class, $certification);
        $this->assertSame(['audience.recordId' => 'Choose a certification.'], $certification->fields);
        $this->assertInstanceOf(ShownRefusal::class, $none);
        $this->assertSame('invalidArgument', $none->code);
    }

    public function test_a_new_text_is_sent_whole_as_a_version_and_a_new_audience_alone(): void
    {
        $document = self::document(['set' => 'roleHolders', 'record' => self::record('RoleRoleRoleRoleRole01')->toArray()]);
        $same = self::sent(['title' => 'Rules', 'body' => "Line one.\r\nLine two.", 'audience' => 'roleHolders', 'roleId' => 'RoleRoleRoleRoleRole01']);
        $title = self::sent(['title' => 'New rules', 'body' => "Line one.\nLine two.", 'audience' => 'roleHolders', 'roleId' => 'RoleRoleRoleRoleRole01']);
        $audience = self::sent(['title' => 'Rules', 'body' => "Line one.\nLine two.", 'audience' => 'everyone']);

        $this->assertNull($same->toVersion($document), 'Nothing differs, so no version is sent.');
        $this->assertNull($same->toAudience($document));
        $version = $title->toVersion($document);
        $this->assertInstanceOf(PublishDocumentVersionRequest::class, $version);
        $this->assertSame(['New rules', "Line one.\nLine two."], [$version->title, $version->body], 'A version is sent whole.');
        $this->assertNull($title->toAudience($document), 'An audience left as it was is not sent again.');
        $this->assertNull($audience->toVersion($document));
        $change = $audience->toAudience($document);
        $this->assertInstanceOf(ChangeDocumentRequest::class, $change);
        $this->assertNull($change->audience, 'Everyone is sent as no audience.');
        $this->assertSame(['audience' => null], $change->toArray(), 'The audience is sent alone, with nothing of the menu.');
    }

    public function test_the_forms_start_from_the_document_as_it_stands(): void
    {
        $input = DocumentInput::fromDocument(self::document(['set' => 'onPlan', 'record' => self::record(self::PLAN)->toArray()]));
        $holders = DocumentInput::fromDocument(self::document(['set' => 'certificationHolders', 'record' => self::record(self::CERTIFICATION)->toArray()]));

        $this->assertSame(['Rules', 'onPlan', self::PLAN, '', ''], [$input->title, $input->audience, $input->planId, $input->roleId, $input->certificationId]);
        $this->assertSame(['certificationHolders', '', self::CERTIFICATION], [$holders->audience, $holders->planId, $holders->certificationId]);
        $this->assertSame('everyone', DocumentInput::fromDocument(self::document(null))->audience);
        $this->assertSame(['goodStanding', true], [DocumentInput::blank()->audience, DocumentInput::blank()->inMenu], 'A new document starts in the menu.');
    }

    public function test_a_file_is_put_at_the_name_given_or_its_own_made_fit(): void
    {
        $this->assertSame('rules.pdf', AddDocumentFile::nameOf(' rules.pdf ', 'other.pdf'));
        $this->assertSame('Shop-rules-final.pdf', AddDocumentFile::nameOf('', 'Shop rules (final).pdf'));
        $this->assertSame('map.png', AddDocumentFile::nameOf('', '..map.png'));
        $this->assertNull(AddDocumentFile::nameOf('../rules', 'rules.pdf'));
        $this->assertNull(AddDocumentFile::nameOf('', '((()))'));
    }

    public function test_a_documents_facts_are_said_in_words(): void
    {
        $this->assertSame('Everyone', DocumentWords::audience(null));
        $this->assertSame('Members on the plan Sample basic', DocumentWords::audience(new DocumentAudience(PeopleSetKey::OnPlan, self::record(self::PLAN, 'Sample basic'))));
        $this->assertSame('People who hold a role', DocumentWords::audience(new DocumentAudience(PeopleSetKey::RoleHolders, null)));
        $this->assertSame('Holders of the certification Sample lathe', DocumentWords::audience(new DocumentAudience(PeopleSetKey::CertificationHolders, self::record(self::CERTIFICATION, 'Sample lathe'))));
        $this->assertSame(['Holders of a certification', 'People registered for a session', 'Instructors'], [
            DocumentWords::audience(new DocumentAudience(PeopleSetKey::CertificationHolders, null)),
            DocumentWords::audience(new DocumentAudience(PeopleSetKey::SessionRegistrants, self::record(self::PLAN))),
            DocumentWords::audience(new DocumentAudience(PeopleSetKey::Instructors, null)),
        ]);
        $this->assertSame('Members nearby', DocumentWords::audience(new DocumentAudience('membersNearby', null)), 'A set a newer server sends reads as its own words.');
        $this->assertSame(['999 bytes', '1 byte', '1.5 KB', '2.5 MB'], [DocumentWords::size(999), DocumentWords::size(1), DocumentWords::size(1500), DocumentWords::size(2500000)]);
        $this->assertSame('PDF document', DocumentWords::type(StoredFileType::Pdf));
        $this->assertSame('![map.png](file:FileFileFileFileFile01)', DocumentWords::mark('FileFileFileFileFile01', 'map.png', StoredFileType::Png));
        $this->assertSame('[rules.pdf](file:FileFileFileFileFile01)', DocumentWords::mark('FileFileFileFileFile01', 'rules.pdf', StoredFileType::Pdf));
    }

    /**
     * The record an audience names, by an id and a name.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     */
    private static function record(string $id, string $name = 'Sample record'): PeopleSetRecord
    {
        return new PeopleSetRecord($id, '"r908f5241b1be3f2943170093df07e1e1"', $name);
    }
}
