<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area as CatalogueArea;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Requirements\Requirement;
use App\Services\Documents\DocumentRepository;
use App\Support\ActedBy;
use App\Support\Refusal;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * An area's list of requirements, an agreement signed or the ID check, set whole and answered with what each area
 * above lists (ACC-30).
 */
final class AreaRequirementListTest extends AreasTestCase
{
    private TestAgreements $agreements;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->agreements = $this->app->make(TestAgreements::class);
    }

    public function test_a_list_is_set_read_back_in_order_left_unchanged_by_certifications_alone_cleared_when_empty_and_audited(): void
    {
        $admin = $this->manager();
        $id = $this->area($admin['headers']);
        $agreement = $this->agreement();
        $expected = [
            ['type' => 'agreement', 'document' => ['id' => $agreement->public_id, 'title' => $this->titleOf($agreement), 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null], 'from' => null],
            ['type' => 'identityCheck', 'document' => null, 'from' => null],
        ];

        $set = $this->set($admin['headers'], $id, [['type' => 'agreement', 'documentId' => $agreement->public_id], ['type' => 'identityCheck']])->assertStatus(200);

        $this->assertSame($expected, self::withoutTags($set->json('requirements')));
        $this->assertSame($expected, self::withoutTags($this->callOperation('GET', '/api/v1/areas/'.$id, headers: $admin['headers'])->assertStatus(200)->json('requirements')));
        $rows = $this->rowsOf($id);
        $this->assertSame(['created', 'created'], DB::table('audit_entries')->where('record_type', 'requirement')->where('operation_id', 'setAreaRequirements')->whereIn('record_public_id', $rows)->orderBy('id')->pluck('action')->all());

        $this->set($admin['headers'], $id, null)->assertStatus(200)->assertJsonCount(2, 'requirements');
        $this->assertSame($rows, $this->rowsOf($id), 'Certifications sent alone leave the list as it was.');
        $this->set($admin['headers'], $id, [])->assertStatus(200)->assertJsonPath('requirements', []);
        $this->assertSame([], $this->rowsOf($id));
    }

    public function test_a_retired_area_takes_no_list(): void
    {
        $admin = $this->manager();
        $id = $this->area($admin['headers']);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$id.'/retire', ['moveTo' => $this->area($admin['headers'])], headers: $admin['headers'])->assertStatus(200);

        $this->set($admin['headers'], $id, [['type' => 'identityCheck']])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([], $this->rowsOf($id));
    }

    public function test_an_area_three_levels_down_reads_what_each_area_above_lists_the_nearest_first_each_once(): void
    {
        $admin = $this->manager();
        [$top, $middle, $bottom] = $this->chain($admin['headers'], 3);
        $placeAgreement = $this->agreement();
        $shopRules = $this->agreement();
        $this->set($admin['headers'], $top, [['type' => 'agreement', 'documentId' => $placeAgreement->public_id], ['type' => 'identityCheck']])->assertStatus(200);
        $this->set($admin['headers'], $middle, [['type' => 'agreement', 'documentId' => $shopRules->public_id], ['type' => 'agreement', 'documentId' => $placeAgreement->public_id]])->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/areas/'.$bottom, headers: $admin['headers'])->assertStatus(200);

        $this->assertSame([
            ['agreement', $shopRules->public_id, $middle],
            ['agreement', $placeAgreement->public_id, $middle],
            ['identityCheck', null, $top],
        ], array_map(static fn (array $item): array => [$item['type'], $item['document']['id'] ?? null, $item['from']['id'] ?? null], (array) $read->json('requirements')));
    }

    public function test_a_tool_reads_what_its_area_and_each_area_above_list_and_a_tool_in_no_area_what_the_top_areas_list_each_from_its_area(): void
    {
        $admin = $this->manager();
        [$top, $shop] = $this->chain($admin['headers'], 2);
        $otherTop = $this->area($admin['headers']);
        $houseRules = $this->agreement();
        $shopRules = $this->agreement();
        $otherSite = $this->agreement();
        $this->set($admin['headers'], $top, [['type' => 'agreement', 'documentId' => $houseRules->public_id], ['type' => 'identityCheck']])->assertStatus(200);
        $this->set($admin['headers'], $shop, [['type' => 'agreement', 'documentId' => $shopRules->public_id], ['type' => 'agreement', 'documentId' => $houseRules->public_id]])->assertStatus(200);
        $this->set($admin['headers'], $otherTop, [['type' => 'agreement', 'documentId' => $otherSite->public_id]])->assertStatus(200);
        $asked = static fn (array $items): array => array_map(static fn (array $item): array => [$item['type'], $item['document']['id'] ?? null, $item['from']['id'] ?? null], $items);

        $inShop = $this->callOperation('GET', '/api/v1/tools/'.$this->tool($admin['headers'], $shop).'?include=requirements', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([
            ['agreement', $shopRules->public_id, $shop],
            ['agreement', $houseRules->public_id, $shop],
            ['identityCheck', null, $top],
        ], $asked((array) $inShop->json('included.requirements.items')), 'A tool lists none of its own: every row names the area it comes from, the nearest first, each once.');
        $this->assertSame(3, $inShop->json('included.requirements.totalSize'), 'The include is the first page of the list, with its total.');
        $this->assertSame(['id' => $houseRules->public_id, 'title' => $this->titleOf($houseRules), 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null], self::withoutTags($inShop->json('included.requirements.items.1.document')));

        $nowhere = $asked($this->everyRequirementOf($this->tool($admin['headers']), $admin['headers']));
        $ours = array_values(array_filter($nowhere, static fn (array $each): bool => in_array($each[1], [$houseRules->public_id, $shopRules->public_id, $otherSite->public_id], true)));
        $this->assertSame([['agreement', $houseRules->public_id, $top], ['agreement', $otherSite->public_id, $otherTop]], $ours, 'A tool in no area asks what every area at the top lists, each from its area.');
        $this->assertNotContains(null, array_column($nowhere, 2), 'Every row of a tool names its area.');
    }

    public function test_each_rule_of_the_list_is_refused_with_its_code_and_field_and_a_certification_still_lists_a_credential(): void
    {
        $admin = $this->manager();
        $id = $this->area($admin['headers']);
        $agreement = $this->agreement();
        $notSigned = $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->clearSigning($notSigned, null));
        $retired = $this->agreement();
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->retire($retired, ActedBy::system(), null));
        $agreed = ['type' => 'agreement', 'documentId' => $agreement->public_id];
        $malformed = [
            'a credential' => [[['type' => 'credential', 'accepts' => 'accessCard']], 'requirements.0.type'],
            'one agreement twice' => [[$agreed, $agreed], 'requirements.1.documentId'],
            'two checks' => [[['type' => 'identityCheck'], ['type' => 'identityCheck']], 'requirements'],
            'a document on the check' => [[['type' => 'identityCheck', 'documentId' => $agreement->public_id]], 'requirements.0.documentId'],
            'too many' => [array_fill(0, 26, ['type' => 'identityCheck']), 'requirements'],
        ];

        foreach ($malformed as $what => [$list, $field]) {
            $refused = $this->set($admin['headers'], $id, $list)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), $what);
        }
        $credential = $this->set($admin['headers'], $id, [['type' => 'credential', 'accepts' => 'accessCard']]);
        $this->assertSame(['An area does not list a credential.'], (array) $credential->json('error.fields')['requirements.0.type']);
        $this->assertArrayNotHasKey('requirements.0.accepts', (array) $credential->json('error.fields'));
        foreach (['not on record' => $this->ids->next()->value, 'not an agreement' => $notSigned->public_id, 'retired' => $retired->public_id] as $what => $documentId) {
            $refused = $this->set($admin['headers'], $id, [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => $documentId]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
            $this->assertSame(['requirements.1.documentId'], array_keys((array) $refused->json('error.fields')), $what);
        }
        $this->assertSame([], $this->rowsOf($id));

        $keeper = $this->admin(self::everyPermissionOf([CatalogueArea::Certifications]));
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Card holders '.$this->ids->next()->value, 'requirements' => [['type' => 'credential', 'accepts' => 'accessCard']]], $keeper['headers'])
            ->assertStatus(201)->assertJsonPath('requirements.0.type', 'credential');
    }

    public function test_an_agreement_an_area_lists_is_not_retired_nor_cleared_of_signing_until_it_is_off_the_list_or_the_area_is_retired(): void
    {
        $admin = $this->manager();
        $documents = $this->app->make(DocumentRepository::class);
        $name = 'Requiring area '.$this->ids->next()->value;
        $byRemoval = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => $name], $admin['headers'])->assertStatus(201)->json('id');
        $byRetiring = $this->area($admin['headers']);
        $removed = $this->agreement();
        $retiredWith = $this->agreement();
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $signedAgreements->requireOn($this->record($byRemoval), $removed);
        $signedAgreements->requireOn($this->record($byRetiring), $retiredWith);

        foreach ([$removed, $retiredWith] as $agreement) {
            $retire = $documents->retire($agreement, ActedBy::system(), null);
            $clear = $documents->clearSigning($agreement, null);
            $this->assertInstanceOf(Refusal::class, $retire);
            $this->assertInstanceOf(Refusal::class, $clear);
            $this->assertSame(['documentInUse', 'documentInUse'], [$retire->code->value, $clear->code->value]);
        }
        $retire = $documents->retire($removed, ActedBy::system(), null);
        $clear = $documents->clearSigning($removed, null);
        $this->assertInstanceOf(Refusal::class, $retire);
        $this->assertInstanceOf(Refusal::class, $clear);
        $this->assertSame("You can't delete it while {$name} requires it. Take it off that area's requirements first.", $retire->message);
        $this->assertSame("You can't turn off signing while {$name} requires it. Take it off that area's requirements first.", $clear->message);

        $this->set($admin['headers'], $byRemoval, [])->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$byRetiring.'/retire', ['moveTo' => $this->area($admin['headers'])], headers: $admin['headers'])->assertStatus(200);

        foreach ([$removed, $retiredWith] as $agreement) {
            $this->assertInstanceOf(Document::class, $documents->clearSigning($agreement, null));
            $this->assertInstanceOf(Document::class, $documents->retire($agreement->refresh(), ActedBy::system(), null));
        }
    }

    /**
     * Set what an area requires through the operation, with its tag as the caller reads it now: no
     * certifications, and the list where one is given.
     *
     * @param  array<string, string>  $as  Who sets it.
     * @param  string  $id  The area.
     * @param  ?list<array<string, string>>  $requirements  The list; null to leave it out.
     * @return TestResponse<Response>
     */
    private function set(array $as, string $id, ?array $requirements): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], ...($requirements === null ? [] : ['requirements' => $requirements])], $as);
    }

    /**
     * Every row of a tool's list of requirements, read page after page through its operation.
     *
     * @param  string  $toolId  The tool.
     * @param  array<string, string>  $as  Who reads it.
     * @return list<array<string, mixed>>
     */
    private function everyRequirementOf(string $toolId, array $as): array
    {
        $rows = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/tools/'.$toolId.'/requirements?limit=200'.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), headers: $as)->assertStatus(200);
            $rows = [...$rows, ...array_values((array) $page->json('items'))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $rows;
    }

    /**
     * An agreement of its own, made through the documents.
     */
    private function agreement(): Document
    {
        return $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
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
     * An area's record.
     *
     * @param  string  $id  The area.
     */
    private function record(string $id): Area
    {
        $area = $this->stored(Area::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * The public ids of an area's requirement rows, in its order.
     *
     * @param  string  $id  The area.
     * @return list<string>
     */
    private function rowsOf(string $id): array
    {
        $key = $this->stored(Area::class)->where('public_id', $id)->value('id');

        return array_values(array_map('strval', $this->stored(Requirement::class)->where('area_id', $key)->orderBy('position')->pluck('public_id')->all()));
    }
}
