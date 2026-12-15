<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Places\ChangePlace;
use App\Support\Admin\RequirementWords;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * An area's requirements on its page, a group of its form (docs/design.md ACC-30), with the client faked: the
 * group Requirements draws the area's own rows, offering an agreement signed and the ID check, and those from
 * each area above under them, read only, naming that area; the head's Save sends the rows whole, only where
 * they changed from what the page drew, with the area's own certifications as a read just before the calls
 * gives them and the tag the page was drawn with, through the reauthentication; a refused row is drawn on that
 * row in the server's words; a save over a change made meanwhile is drawn again with the rows typed and the
 * requirements as they now stand; a read at the save that gives no certifications sends nothing; where the
 * list of agreements is refused the group draws the requirements in words and sends nothing; and the group is
 * drawn disabled with the kit's sentence for a person who may not manage areas. A tool's page lists what its
 * area and each area above require, read only, with no form.
 */
final class AreaRequirementsScreensTest extends AdminScreenTestCase
{
    /** The version tag the page is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** A version tag the API gives after a change made meanwhile. */
    private const string NEWER = '"r0c1d2e3f405162738495a6b7c8d9e0f1"';

    /** The permissions of a person who manages areas. */
    private const array MANAGER = ['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit'];

    public function test_the_group_draws_the_areas_own_rows_offering_an_agreement_and_the_id_check_and_those_from_above_as_text(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([
            self::agreementRow('shop', 'Shop rules'),
            ['type' => 'identityCheck', 'document' => null, 'from' => null],
            self::agreementRow('rules', 'House rules', 'main', 'Main building'),
        ]);
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules']), A::agreement('shop', 1, ['title' => 'Shop rules'])]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/documents')[0]['query']['signing'] ?? null, 'The agreements are those that must be signed.');
        $this->assertSame(2, substr_count($html, 'data-testid="requirementRow"') - 1, 'The area\'s own two rows, and the empty one in the template.');
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('shop').'"\s*selected>Shop rules</option>#s', $html);
        $this->assertMatchesRegularExpression('#name="requirements\[1\]\[type\]".*?<option value="identityCheck"\s*selected>ID check</option>#s', $html);
        $page->assertSeeInOrder(['Access', 'Requirements', '+ Add requirement', 'Agreement signed', 'House rules', 'From', 'Main building', RequirementWords::AREA_RULE]);
        $page->assertSee('<a href="http://localhost/admin/documents/'.A::id('rules').'">House rules</a>', false)->assertSee('<a href="http://localhost/admin/areas/'.A::id('main').'">Main building</a>', false);
        $page->assertDontSee('Card or badge')->assertDontSee('name="requirements[0][accepts]"', false)->assertDontSee('Edit requirements')->assertDontSee('/requirements/edit', false);
        $this->assertSame(1, substr_count($html, 'data-testid="areaRequirementFromAbove"'));
        $this->assertSame('[{"type":"agreement","documentId":"'.A::id('shop').'","accepts":""},{"type":"identityCheck","documentId":"","accepts":""}]', PlaceEditScreensTest::fieldsOf($html)[ChangePlace::DRAWN_REQUIREMENTS]);
        foreach (['/requirements/edit', '/requirements'] as $gone) {
            $this->assertContains($this->get('/admin/areas/'.$id.$gone)->getStatusCode(), [404, 405], $gone.' draws nothing.');
        }
        $this->assertContains($this->put('/admin/areas/'.$id.'/requirements', ['etag' => self::TAG])->getStatusCode(), [404, 405], 'The old form\'s save is gone.');
    }

    public function test_a_viewer_is_drawn_the_group_disabled_with_the_kits_sentence_and_no_agreements_are_read(): void
    {
        $this->signInHolding(['access.area.view']);
        $this->answerArea([self::agreementRow('shop', 'Shop rules')]);

        $html = (string) $this->get('/admin/areas/'.A::id('wood'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<fieldset class="mb-0" disabled data-testid="areaRequirementsField">#', $html);
        $this->assertStringContainsString('data-testid="areaRequirementsNoPermission">'.NoPermission::WORDS, $html);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('shop').'"\s*selected>Shop rules</option>#s', $html, 'The rows are drawn as they stand.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents'));
    }

    public function test_saving_sends_the_rows_whole_with_the_areas_certifications_as_read_at_the_save_through_the_reauthentication(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([self::agreementRow('shop', 'Shop rules')], [
            ['certification' => ['id' => A::id('saw'), 'etag' => '"red454e0a4057fae18ccb8bb06cca4564"', 'name' => 'Track saw'], 'required' => true, 'area' => null],
            ['certification' => ['id' => A::id('orient'), 'etag' => '"rf5c4c50fcc59095aea7a57ebb8da8b86"', 'name' => 'Orientation'], 'required' => true, 'area' => self::areaSummary('main', 'Main building')],
        ], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules']), A::agreement('shop', 1, ['title' => 'Shop rules'])]));
        $fields = PlaceEditScreensTest::fieldsOf((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent());

        $this->sendThroughReauthentication('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area, '/admin/areas/'.$id, 'PATCH', '/admin/areas/'.$id,
            [...$fields, 'requirements' => [
                0 => ['type' => 'identityCheck', 'documentId' => A::id('shop')],
                3 => ['type' => 'agreement', 'documentId' => ''],
                4 => ['type' => 'agreement', 'documentId' => A::id('lift')],
            ]], 'setAreaRequirements', ['areaId' => $id])
            ->assertRedirect('/admin/areas/'.$id);

        $sent = $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements');
        $this->assertSame([
            'certifications' => [['certificationId' => A::id('saw'), 'required' => true]],
            'requirements' => [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => A::id('lift')]],
        ], $sent[1]['body'], 'Exactly what the old form sent for the same rows: the area\'s own certifications, none from above.');
        $this->assertSame($area['etag'], $sent[1]['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/areas/'.$id), 'Nothing else changed, so nothing else is sent.');
    }

    public function test_a_save_that_leaves_the_rows_as_drawn_sends_no_requirements_and_asks_no_reauthentication(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([self::agreementRow('shop', 'Shop rules'), ['type' => 'identityCheck', 'document' => null, 'from' => null]], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('shop', 1, ['title' => 'Shop rules'])]));
        $this->api->respond('PATCH', '/api/v1/areas/'.$id, 200, $area);
        $fields = PlaceEditScreensTest::fieldsOf((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent());

        $this->patch('/admin/areas/'.$id, $fields)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/areas/'.$id, [...$fields, 'name' => 'Woodworking'])->assertRedirect('/admin/areas/'.$id);
        unset($fields[ChangePlace::DRAWN_REQUIREMENTS]);
        $this->patch('/admin/areas/'.$id, [...$fields, 'name' => 'Wood room', 'requirements' => []])->assertRedirect('/admin/areas/'.$id);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements'), 'Rows as drawn, or a post without what they were drawn with, send none.');
        $this->assertCount(2, $this->api->callsTo('PATCH', '/api/v1/areas/'.$id));
    }

    public function test_a_refused_row_is_drawn_on_that_row_in_the_servers_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $this->api->respond('PUT', '/api/v1/areas/'.$id.'/requirements', 400, A::refusal('invalidArgument', 'Some of what you entered is not right.', [
            'requirements.1.documentId' => 'Each agreement is named once.',
        ]));
        $fields = PlaceEditScreensTest::fieldsOf((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent());

        $this->patch('/admin/areas/'.$id, [...$fields, 'requirements' => [
            2 => ['type' => 'agreement', 'documentId' => A::id('lift')],
            5 => ['type' => 'agreement', 'documentId' => A::id('lift')],
        ]])->assertRedirect('/admin/areas/'.$id);

        $page = $this->get('/admin/areas/'.$id);
        $page->assertSee('data-testid="refusal"', false)->assertSee('Some of what you entered is not right.');
        $this->assertMatchesRegularExpression('/<select class="form-select is-invalid" id="place-requirements-1-documentId"/', (string) $page->getContent());
        $page->assertSeeInOrder(['name="requirements[0][type]"', 'name="requirements[1][documentId]"', 'Each agreement is named once.'], false);
    }

    public function test_saving_sends_the_tag_the_page_was_drawn_with_and_not_the_tag_of_the_read_at_the_save(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $fields = PlaceEditScreensTest::fieldsOf((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent());
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, ['etag' => self::NEWER] + $area);
        $this->api->respond('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area);

        $this->patch('/admin/areas/'.$id, [...$fields, 'requirements' => [0 => ['type' => 'identityCheck', 'documentId' => '']]])->assertRedirect('/admin/areas/'.$id);

        $this->assertSame($area['etag'], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_save_over_a_change_made_meanwhile_is_drawn_again_with_the_rows_typed(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $this->api->respond('PUT', '/api/v1/areas/'.$id.'/requirements', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $fields = PlaceEditScreensTest::fieldsOf((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent());

        $this->patch('/admin/areas/'.$id, [...$fields, 'requirements' => [0 => ['type' => 'agreement', 'documentId' => A::id('lift')]]])->assertRedirect('/admin/areas/'.$id);

        $page = $this->get('/admin/areas/'.$id)->assertOk();
        $page->assertSee('data-testid="refusal"', false)->assertSee(self::CHANGED_SINCE)->assertSee('data-testid="requirementsNow">Current requirements: none.</p>', false);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('lift').'"\s*selected>Lifting rules</option>#s', (string) $page->getContent());
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements'));
    }

    public function test_where_the_read_at_the_save_gives_no_certifications_nothing_is_sent_and_the_page_says_to_try_again(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([], [['certification' => ['id' => A::id('orient'), 'etag' => '"rf5c4c50fcc59095aea7a57ebb8da8b86"', 'name' => 'Orientation'], 'required' => true, 'area' => null]], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $fields = PlaceEditScreensTest::fieldsOf((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent());
        unset($area['certifications']);
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, $area);

        $this->patch('/admin/areas/'.$id, [...$fields, 'requirements' => [0 => ['type' => 'agreement', 'documentId' => A::id('lift')]]])->assertRedirect('/admin/areas/'.$id);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements'));
        $this->get('/admin/areas/'.$id)->assertOk()->assertSee('data-testid="refusal"', false)->assertSee(ChangePlace::NOT_READ);
    }

    public function test_where_the_agreements_are_refused_the_group_draws_the_requirements_in_words_and_sends_none(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([self::agreementRow('shop', 'Shop rules')], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 403, A::refusal('addressNotAllowed', 'You can\'t see documents from this address.'));
        $this->api->respond('PATCH', '/api/v1/areas/'.$id, 200, $area);

        $page = $this->get('/admin/areas/'.$id)->assertOk();

        $page->assertSee('data-testid="ownAreaRequirement">Agreement signed: Shop rules', false)->assertSee('You can&#039;t see documents from this address.', false);
        $fields = PlaceEditScreensTest::fieldsOf((string) $page->getContent());
        $this->assertArrayNotHasKey(ChangePlace::DRAWN_REQUIREMENTS, $fields);
        $this->patch('/admin/areas/'.$id, [...$fields, 'name' => 'Woodworking', 'requirements' => []])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements'), 'The area keeps its requirements.');
    }

    public function test_a_tools_page_lists_what_its_areas_require_read_only_each_from_its_area(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('saw');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, ['hardware' => [], 'certifications' => [], 'requirements' => [
            self::agreementRow('shop', 'Shop rules', 'wood', 'Wood shop'),
            ['type' => 'identityCheck', 'document' => null, 'from' => self::areaSummary('main', 'Main building')],
        ]] + PlaceScreensTest::tool('saw', 'Track saw', self::areaSummary('wood', 'Wood shop')));

        $page = $this->get('/admin/tools/'.$id)->assertOk();

        $page->assertSeeInOrder(['Requires', 'This tool requires no certification.', 'Requirements', 'Type', 'Agreement', 'From',
            'Agreement signed', 'Shop rules', 'From', 'Wood shop', 'ID check', 'From', 'Main building', RequirementWords::AREA_RULE]);
        $page->assertSee('<a href="http://localhost/admin/documents/'.A::id('shop').'">Shop rules</a>', false);
        $page->assertSee('From <a href="http://localhost/admin/areas/'.A::id('main').'">Main building</a>', false);
        $page->assertDontSee('Edit requirements')->assertDontSee('This area')->assertDontSee('/requirements/edit"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="areaRequirementFromAbove"'));

        $none = A::id('lathe');
        $this->api->respond('GET', '/api/v1/tools/'.$none, 200, ['hardware' => [], 'certifications' => [], 'requirements' => []] + PlaceScreensTest::tool('lathe', 'Lathe'));
        $this->get('/admin/tools/'.$none)->assertOk()->assertSee('<p class="mb-2" data-testid="areaRequirementsNone">None</p>', false);
    }

    /**
     * Answer the wood shop's read, inside the main building, with its requirements and certifications, and
     * the list of areas its page reads.
     *
     * @param  list<array<string, mixed>>  $requirements  Its requirements, as the read gives them.
     * @param  list<array<string, mixed>>  $certifications  Its certifications, as the read gives them.
     * @param  bool  $fallback  Whether the read answers every call, and not the next one alone.
     * @return array<string, mixed> The area as answered.
     */
    private function answerArea(array $requirements, array $certifications = [], bool $fallback = false): array
    {
        $area = ['hardware' => [], 'certifications' => $certifications, 'requirements' => $requirements] + PlaceScreensTest::area('wood', 'Wood shop', parent: 'main');
        if ($fallback) {
            $this->api->fallback('GET', '/api/v1/areas/'.A::id('wood'), 200, $area);
        } else {
            $this->api->respond('GET', '/api/v1/areas/'.A::id('wood'), 200, $area);
        }
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('wood', 'Wood shop', parent: 'main')]));

        return $area;
    }

    /**
     * A requirement of an agreement signed, as an area's read gives it.
     *
     * @param  string  $word  The word the document's id is made from.
     * @param  string  $title  The document's title.
     * @param  ?string  $fromWord  The word of the area above it comes from; null for the area's own.
     * @param  ?string  $fromName  That area's name.
     * @return array<string, mixed>
     */
    private static function agreementRow(string $word, string $title, ?string $fromWord = null, ?string $fromName = null): array
    {
        return [
            'type' => 'agreement',
            'document' => ['id' => A::id($word), 'etag' => '"r9fa68c70f924ee0d49e4c64c74d6a9d7"', 'title' => $title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null],
            'from' => $fromWord === null ? null : self::areaSummary($fromWord, (string) $fromName),
        ];
    }

    /**
     * An area named in an answer.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, string>
     */
    private static function areaSummary(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r34eab55e5234f89710f40a65c3b5e0e9"', 'name' => $name];
    }
}
