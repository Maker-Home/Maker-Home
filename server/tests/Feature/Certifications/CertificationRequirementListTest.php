<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Requirements\Requirement;
use App\Services\Documents\DocumentRepository;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * A certification's list of requirements (docs/design.md CERT-15): what a person must have before it is granted
 * to them, taken whole by both writes and answered by every answer of the certification, in order, each type with
 * its own fields. Left out of a change it is unchanged, and empty clears it; each row is audited as a change of
 * the certification. A deleted certification takes no change. Each rule of the list is refused once with its code
 * and field, and making one keeps them as a change does. Who may write it is who may write the certification. An
 * agreement a certification not deleted requires is neither retired nor cleared of its signing. The clock stands
 * still.
 */
final class CertificationRequirementListTest extends CertificationsTestCase
{
    private TestAgreements $agreements;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->agreements = $this->app->make(TestAgreements::class);
    }

    public function test_made_with_a_list_it_is_read_back_in_order_with_each_types_fields_on_every_answer(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreement();
        $list = [['type' => 'credential', 'accepts' => 'either'], ['type' => 'agreement', 'documentId' => $agreement->public_id], ['type' => 'identityCheck']];
        $expected = [
            ['type' => 'credential', 'document' => null, 'accepts' => 'either'],
            ['type' => 'agreement', 'document' => ['id' => $agreement->public_id, 'title' => $this->titleOf($agreement), 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null], 'accepts' => null],
            ['type' => 'identityCheck', 'document' => null, 'accepts' => null],
        ];

        $made = $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Requires '.$this->ids->next()->value, 'requirements' => $list], $admin['headers'])->assertStatus(201);
        $id = (string) $made->json('id');

        $this->assertSame($expected, self::withoutTags($made->json('requirements')));
        $this->assertSame($expected, self::withoutTags($this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200)->json('requirements')));
        $row = collect((array) $this->callOperation('GET', '/api/v1/certifications?limit=200', headers: $admin['headers'])->assertStatus(200)->json('items'))->firstWhere('id', $id);
        $this->assertIsArray($row);
        $this->assertSame($expected, self::withoutTags($row['requirements']));
        $plain = $this->certification($admin['headers']);
        $this->callOperation('GET', '/api/v1/certifications/'.$plain, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('requirements', []);
    }

    public function test_a_change_replaces_it_whole_leaves_it_unchanged_when_left_out_clears_it_when_empty_and_is_audited(): void
    {
        $admin = $this->keeper();
        $first = $this->agreement();
        $second = $this->agreement();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $first->public_id], ['type' => 'identityCheck']]]);
        $rowsBefore = $this->rowsOf($id);

        $this->change($id, $admin['headers'], ['requirements' => [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => $second->public_id], ['type' => 'credential', 'accepts' => 'accessCard']]])
            ->assertStatus(200)->assertJsonPath('requirements.0.type', 'identityCheck')->assertJsonPath('requirements.1.document.id', $second->public_id)->assertJsonPath('requirements.2.accepts', 'accessCard');
        $this->assertSame($rowsBefore[1], $this->rowsOf($id)[0], 'The ID check keeps its row at its new place.');

        $this->change($id, $admin['headers'], ['description' => 'Changed alone.'])->assertStatus(200)->assertJsonCount(3, 'requirements');
        $same = $this->rowsOf($id);
        $this->change($id, $admin['headers'], ['requirements' => [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => $second->public_id], ['type' => 'credential', 'accepts' => 'accessCard']]])->assertStatus(200);
        $this->assertSame($same, $this->rowsOf($id), 'The same list writes nothing.');
        $this->change($id, $admin['headers'], ['requirements' => []])->assertStatus(200)->assertJsonPath('requirements', []);
        $this->assertSame([], $this->rowsOf($id));

        $actions = DB::table('audit_entries')->where('record_type', 'requirement')->where('operation_id', 'changeCertification')->whereIn('record_public_id', [...$rowsBefore, ...$same])->orderBy('id')->pluck('action')->all();
        $this->assertSame(['deleted', 'updated', 'created', 'created', 'deleted', 'deleted', 'deleted'], $actions);
        $this->assertSame([$admin['person']->public_id], DB::table('audit_entries')->where('record_type', 'requirement')->whereIn('record_public_id', $same)->pluck('actor_person_id')->unique()->values()->all());
    }

    public function test_a_deleted_certification_takes_no_change_and_keeps_its_list(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, null, $admin['headers'])->assertStatus(200);

        $this->change($id, $admin['headers'], ['requirements' => []])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertCount(1, $this->rowsOf($id));
        $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('requirements.0.type', 'identityCheck');
    }

    public function test_each_rule_of_the_list_is_refused_with_its_code_and_field_and_nothing_is_written(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreement();
        $notSigned = $this->document();
        $retired = $this->agreement();
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->retire($retired, ActedBy::system(), null));
        $id = $this->certification($admin['headers']);
        $agreed = ['type' => 'agreement', 'documentId' => $agreement->public_id];
        $malformed = [
            'requirements' => [array_fill(0, 26, ['type' => 'identityCheck']), 'requirements'],
            'type' => [[['type' => 'photo']], 'requirements.0.type'],
            'field' => [[['type' => 'identityCheck', 'note' => 'More.']], 'requirements.0.note'],
            'no document' => [[['type' => 'agreement']], 'requirements.0.documentId'],
            'a document elsewhere' => [[['type' => 'identityCheck', 'documentId' => $agreement->public_id]], 'requirements.0.documentId'],
            'no accepts' => [[['type' => 'credential']], 'requirements.0.accepts'],
            'accepts elsewhere' => [[$agreed + ['accepts' => 'badge']], 'requirements.0.accepts'],
            'accepts unknown' => [[['type' => 'credential', 'accepts' => 'key']], 'requirements.0.accepts'],
            'two checks' => [[['type' => 'identityCheck'], ['type' => 'identityCheck']], 'requirements'],
            'two credentials' => [[['type' => 'credential', 'accepts' => 'badge'], ['type' => 'credential', 'accepts' => 'accessCard']], 'requirements'],
            'one agreement twice' => [[$agreed, ['type' => 'identityCheck'], $agreed], 'requirements.2.documentId'],
        ];

        foreach ($malformed as $what => [$list, $field]) {
            $refused = $this->change($id, $admin['headers'], ['requirements' => $list])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), $what);
        }
        foreach (['not on record' => $this->ids->next()->value, 'not an agreement' => $notSigned->public_id, 'retired' => $retired->public_id] as $what => $documentId) {
            $refused = $this->change($id, $admin['headers'], ['requirements' => [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => $documentId]]])->assertStatus(422);
            $this->assertSame(['unknownReference', 'Something this names could not be found.'], [$refused->json('error.code'), $refused->json('error.message')], $what);
            $this->assertSame(['requirements.1.documentId'], array_keys((array) $refused->json('error.fields')), $what);
        }
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Refused '.$this->ids->next()->value, 'requirements' => [['type' => 'agreement', 'documentId' => $retired->public_id]]], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $twoChecks = $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Refused '.$this->ids->next()->value, 'requirements' => [['type' => 'identityCheck'], ['type' => 'identityCheck']]], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertArrayHasKey('requirements', (array) $twoChecks->json('error.fields'), 'Making one keeps the rules of the list as a change does.');

        $this->assertSame([], $this->rowsOf($id));
    }

    public function test_a_steward_writes_the_list_of_their_own_areas_certification_and_is_refused_another_as_today(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $ours = $this->certification($admin['headers'], ['areaId' => $shop]);
        $theirs = $this->certification($admin['headers'], ['areaId' => $this->area($admin['headers'])]);
        $steward = $this->limited(HoldingLimitType::Area, $shop);
        $agreement = $this->agreement();
        $list = ['requirements' => [['type' => 'agreement', 'documentId' => $agreement->public_id]]];

        $this->change($ours, $steward['headers'], $list)->assertStatus(200)->assertJsonPath('requirements.0.document.id', $agreement->public_id);
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Steward made '.$this->ids->next()->value, 'areaId' => $shop, ...$list], $steward['headers'])->assertStatus(201)->assertJsonCount(1, 'requirements');

        $this->callOperation('PATCH', '/api/v1/certifications/'.$theirs, $list, ['If-Match' => '"r0"', ...$steward['headers']])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame([], $this->rowsOf($theirs));
    }

    public function test_an_agreement_a_certification_requires_is_not_retired_nor_cleared_of_signing_until_the_requirement_or_the_certification_goes(): void
    {
        $admin = $this->keeper();
        $documents = $this->app->make(DocumentRepository::class);
        $byRemoval = $this->agreement();
        $byDeletion = $this->agreement();
        $name = 'Requiring '.$this->ids->next()->value;
        $removed = (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => $name, 'requirements' => [['type' => 'agreement', 'documentId' => $byRemoval->public_id]]], $admin['headers'])->assertStatus(201)->json('id');
        $deleted = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $byDeletion->public_id]]]);

        foreach ([$byRemoval, $byDeletion] as $agreement) {
            $retire = $documents->retire($agreement, ActedBy::system(), null);
            $clear = $documents->clearSigning($agreement, null);
            $this->assertInstanceOf(Refusal::class, $retire);
            $this->assertInstanceOf(Refusal::class, $clear);
            $this->assertSame(['documentInUse', 'documentInUse'], [$retire->code->value, $clear->code->value]);
        }
        $retire = $documents->retire($byRemoval, ActedBy::system(), null);
        $clear = $documents->clearSigning($byRemoval, null);
        $this->assertInstanceOf(Refusal::class, $retire);
        $this->assertInstanceOf(Refusal::class, $clear);
        $this->assertSame("You can't delete it while {$name} requires it. Take it off that certification's requirements first.", $retire->message);
        $this->assertSame("You can't turn off signing while {$name} requires it. Take it off that certification's requirements first.", $clear->message);

        $this->change($removed, $admin['headers'], ['requirements' => []])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, null, $admin['headers'])->assertStatus(200);

        foreach ([$byRemoval, $byDeletion] as $agreement) {
            $this->assertInstanceOf(Document::class, $documents->clearSigning($agreement, null));
            $this->assertInstanceOf(Document::class, $documents->retire($agreement->refresh(), ActedBy::system(), null));
        }
    }

    /**
     * An agreement of its own, made through the documents.
     */
    private function agreement(): Document
    {
        return $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
    }

    /**
     * A document that need not be signed.
     */
    private function document(): Document
    {
        $agreement = $this->agreement();
        $cleared = $this->app->make(DocumentRepository::class)->clearSigning($agreement, null);
        $this->assertInstanceOf(Document::class, $cleared);

        return $cleared;
    }

    /**
     * The title an agreement stands at.
     *
     * @param  Document  $agreement  The agreement.
     */
    private function titleOf(Document $agreement): string
    {
        return $this->app->make(DocumentRepository::class)->current($agreement)->title;
    }

    /**
     * Change a certification through the operation, with its tag as the caller reads it now.
     *
     * @param  string  $id  The certification.
     * @param  array<string, string>  $as  Who changes it.
     * @param  array<string, mixed>  $body  What changes.
     * @return TestResponse<Response>
     */
    private function change(string $id, array $as, array $body): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, $body, $as);
    }

    /**
     * The public ids of a certification's requirement rows, in its order.
     *
     * @param  string  $id  The certification.
     * @return list<string>
     */
    private function rowsOf(string $id): array
    {
        $key = $this->stored(Certification::class)->where('public_id', $id)->value('id');

        return array_values(array_map('strval', $this->stored(Requirement::class)->where('certification_id', $key)->orderBy('position')->pluck('public_id')->all()));
    }
}
