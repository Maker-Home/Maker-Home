<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Certifications\RequirementRows;
use App\Support\Admin\RequirementWords;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * An area's requirements on the admin's screens (docs/design.md ACC-30), with the client faked: the Requires
 * card lists the area's own, then those from each area above, read only, naming that area, or None; Edit
 * requirements opens a form of the area's own rows, offering an agreement signed and the ID check; its save
 * sends the rows whole with the area's certifications as they stand, through the reauthentication; a refused
 * row is drawn on that row in the server's words; and Edit requirements is drawn disabled for a person who
 * may not manage areas. The save sends the rows only from a form that drew them, with the tag the form was
 * drawn with; a save over a change made meanwhile, or by a person who may not manage the area, changes
 * nothing. A tool's page lists what its area and each area above require, read only, with no form.
 */
final class AreaRequirementsScreensTest extends AdminScreenTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** A version tag the API gives after a change made meanwhile. */
    private const string NEWER = '"r0c1d2e3f405162738495a6b7c8d9e0f1"';

    /** The permissions of a person who manages areas. */
    private const array MANAGER = ['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit'];

    public function test_an_areas_requires_card_lists_its_own_requirements_and_those_from_above_with_edit_requirements(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([
            self::agreementRow('shop', 'Shop rules'),
            self::agreementRow('rules', 'House rules', 'main', 'Main building'),
            ['type' => 'identityCheck', 'document' => null, 'from' => self::areaSummary('main', 'Main building')],
        ]);

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Requires', 'Requirements', 'Edit requirements', 'Type', 'Agreement', 'From',
            'Agreement signed', 'Shop rules', 'This area', 'Agreement signed', 'House rules', 'From', 'Main building', 'ID check', 'From', 'Main building',
            'Every door and tool here, and in every area inside, asks each agreement of everyone.']);
        $page->assertSee('href="http://localhost/admin/areas/'.$id.'/requirements/edit" data-mh-modal data-mh-target="placeHead placeRequires" data-testid="editAreaRequirements"', false);
        $page->assertSee('<a href="http://localhost/admin/documents/'.A::id('shop').'">Shop rules</a>', false);
        $page->assertSee('From <a href="http://localhost/admin/areas/'.A::id('main').'">Main building</a>', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="ownAreaRequirement"'));
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="areaRequirementFromAbove"'));
    }

    public function test_an_area_that_requires_nothing_says_none_and_a_viewer_is_drawn_edit_requirements_disabled(): void
    {
        $this->signInHolding(['access.area.view']);
        $this->answerArea([]);

        $page = $this->get('/admin/areas/'.A::id('wood'));

        $page->assertSee('<p class="mb-2" data-testid="areaRequirementsNone">None</p>', false)->assertDontSee('/requirements/edit"', false);
        PlaceScreensTest::assertDrawnDisabled($page, 'editAreaRequirements');
    }

    public function test_the_form_draws_the_areas_own_rows_and_offers_an_agreement_signed_and_the_id_check(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([
            self::agreementRow('shop', 'Shop rules'),
            ['type' => 'identityCheck', 'document' => null, 'from' => null],
            self::agreementRow('rules', 'House rules', 'main', 'Main building'),
        ]);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules']), A::agreement('shop', 1, ['title' => 'Shop rules'])]));

        $form = $this->get('/admin/areas/'.$id.'/requirements/edit');

        self::assertAdminPage($form);
        $html = (string) $form->getContent();
        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/documents')[0]['query']['signing'] ?? null, 'The agreements are those that must be signed.');
        $this->assertSame(2, substr_count($html, 'data-testid="requirementRow"') - 1, 'The area\'s own two rows, and the empty one in the template.');
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('shop').'"\s*selected>Shop rules</option>#s', $html);
        $this->assertMatchesRegularExpression('#name="requirements\[1\]\[type\]".*?<option value="identityCheck"\s*selected>ID check</option>#s', $html);
        $form->assertSee('+ Add requirement')->assertSee('The ID check is asked before a certification marked as required here')
            ->assertDontSee('Card or badge')->assertDontSee('name="requirements[0][accepts]"', false)->assertDontSee('House rules');
    }

    public function test_saving_sends_the_rows_whole_with_the_areas_certifications_through_the_reauthentication(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([self::agreementRow('shop', 'Shop rules')], [
            ['certification' => ['id' => A::id('saw'), 'etag' => '"red454e0a4057fae18ccb8bb06cca4564"', 'name' => 'Table saw'], 'required' => true, 'area' => null],
            ['certification' => ['id' => A::id('orient'), 'etag' => '"rf5c4c50fcc59095aea7a57ebb8da8b86"', 'name' => 'Orientation'], 'required' => true, 'area' => self::areaSummary('main', 'Main building')],
        ], fallback: true);

        $this->sendThroughReauthentication('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area, '/admin/areas/'.$id.'/requirements/edit', 'PUT', '/admin/areas/'.$id.'/requirements',
            ['etag' => self::TAG, RequirementRows::DRAWN => '1', 'requirements' => [
                0 => ['type' => 'identityCheck', 'documentId' => A::id('shop')],
                3 => ['type' => 'agreement', 'documentId' => ''],
                4 => ['type' => 'agreement', 'documentId' => A::id('lift')],
            ]], 'setAreaRequirements', ['areaId' => $id])
            ->assertRedirect('/admin/areas/'.$id);

        $this->assertSame([
            'certifications' => [['certificationId' => A::id('saw'), 'required' => true]],
            'requirements' => [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => A::id('lift')]],
        ], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[1]['body']);
    }

    public function test_a_refused_row_is_drawn_on_that_row_in_the_servers_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/requirements', 400, A::refusal('malformed', 'Some of what you entered is not right.', [
            'requirements.1.documentId' => 'Each agreement is named once.',
        ]));

        $answer = $this->put('/admin/areas/'.$id.'/requirements', ['etag' => self::TAG, RequirementRows::DRAWN => '1', 'requirements' => [
            2 => ['type' => 'agreement', 'documentId' => A::id('lift')],
            5 => ['type' => 'agreement', 'documentId' => A::id('lift')],
        ]]);

        $answer->assertRedirect('/admin/areas/'.$id.'/requirements/edit');
        $page = $this->get('/admin/areas/'.$id.'/requirements/edit');
        $page->assertSee('data-testid="refusal"', false)->assertSee('Some of what you entered is not right.');
        $this->assertMatchesRegularExpression('/<select class="form-select is-invalid" id="areaRequirements-requirements-1-documentId"/', (string) $page->getContent());
        $page->assertSeeInOrder(['name="requirements[0][type]"', 'name="requirements[1][documentId]"', 'Each agreement is named once.'], false);
    }

    public function test_the_form_draws_its_hidden_field_and_keeps_an_own_agreement_no_longer_offered_for_signing(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([self::agreementRow('shop', 'Shop rules')]);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));

        $form = $this->get('/admin/areas/'.$id.'/requirements/edit')->assertOk();

        $form->assertSee('<input type="hidden" name="'.RequirementRows::DRAWN.'" value="1">', false);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('shop').'"\s*selected>Shop rules</option>#s', (string) $form->getContent());
    }

    public function test_a_post_without_the_hidden_field_leaves_the_list_as_it_is(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = $this->answerArea([self::agreementRow('shop', 'Shop rules')], fallback: true);
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area);

        $this->put('/admin/areas/'.$id.'/requirements', ['etag' => self::TAG])->assertRedirect('/admin/areas/'.$id);

        $this->assertSame(['certifications' => []], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[0]['body']);
    }

    public function test_saving_sends_the_tag_the_form_was_drawn_with_and_not_the_tag_of_its_own_read(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $area = ['etag' => self::NEWER] + $this->answerArea([], fallback: true);
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, $area);
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/requirements', 200, $area);

        $this->put('/admin/areas/'.$id.'/requirements', ['etag' => self::TAG, RequirementRows::DRAWN => '1', 'requirements' => [0 => ['type' => 'identityCheck', 'documentId' => '']]])
            ->assertRedirect('/admin/areas/'.$id);

        $this->assertSame(self::TAG, $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements')[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_save_over_a_change_made_meanwhile_is_drawn_again_with_the_rows_typed(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('wood');
        $this->answerArea([], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/requirements', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));

        $this->put('/admin/areas/'.$id.'/requirements', ['etag' => self::TAG, RequirementRows::DRAWN => '1', 'requirements' => [0 => ['type' => 'agreement', 'documentId' => A::id('lift')]]])
            ->assertRedirect('/admin/areas/'.$id.'/requirements/edit');

        $form = $this->get('/admin/areas/'.$id.'/requirements/edit')->assertOk();
        $form->assertSee('data-testid="refusal"', false)->assertSee(self::CHANGED_SINCE);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('lift').'"\s*selected>Lifting rules</option>#s', (string) $form->getContent());
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements'));
    }

    public function test_a_post_by_a_person_who_may_not_manage_the_area_changes_nothing(): void
    {
        $this->signInHolding(['access.area.view']);
        $id = A::id('wood');
        $this->answerArea([self::agreementRow('shop', 'Shop rules')], fallback: true);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/requirements', 403, A::refusal('permissionMissing', 'You may not manage areas.', [], 'access.area.manage'));

        $this->put('/admin/areas/'.$id.'/requirements', ['etag' => self::TAG, RequirementRows::DRAWN => '1', 'requirements' => []])
            ->assertRedirect('/admin/areas/'.$id.'/requirements/edit');

        $this->get('/admin/areas/'.$id.'/requirements/edit')->assertSee('You may not manage areas.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/requirements'), 'The one write is refused by the server, and nothing else is written.');
    }

    public function test_a_tools_page_lists_what_its_areas_require_read_only_each_from_its_area(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, ['hardware' => [], 'certifications' => [], 'requirements' => [
            self::agreementRow('shop', 'Shop rules', 'wood', 'Wood shop'),
            ['type' => 'identityCheck', 'document' => null, 'from' => self::areaSummary('main', 'Main building')],
        ]] + PlaceScreensTest::tool('saw', 'Table saw', self::areaSummary('wood', 'Wood shop')));

        $page = $this->get('/admin/tools/'.$id)->assertOk();

        $page->assertSeeInOrder(['Requires', 'This tool requires no certification.', 'Requirements', 'Type', 'Agreement', 'From',
            'Agreement signed', 'Shop rules', 'From', 'Wood shop', 'ID check', 'From', 'Main building', RequirementWords::AREA_RULE]);
        $page->assertSee('<a href="http://localhost/admin/documents/'.A::id('shop').'">Shop rules</a>', false);
        $page->assertSee('From <a href="http://localhost/admin/areas/'.A::id('main').'">Main building</a>', false);
        $page->assertDontSee('Edit requirements')->assertDontSee('This area')->assertDontSee('/requirements/edit"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="areaRequirementFromAbove"'));

        $none = A::id('lathe');
        $this->api->answer('GET', '/api/v1/tools/'.$none, 200, ['hardware' => [], 'certifications' => [], 'requirements' => []] + PlaceScreensTest::tool('lathe', 'Lathe'));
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
            $this->api->answer('GET', '/api/v1/areas/'.A::id('wood'), 200, $area);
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
            'document' => ['id' => A::id($word), 'etag' => '"r9fa68c70f924ee0d49e4c64c74d6a9d7"', 'title' => $title, 'mustBeSigned' => true, 'linkAddress' => null],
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
