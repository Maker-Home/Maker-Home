<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Repeater;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A certification's Requirements on the admin's screens (docs/design.md CERT-15), with the client faked: the
 * form's rows drawn from the certification, with the agreements that may be chosen; what the form sends for
 * each type; "+ Add requirement" and Remove with script off; the server's refusal of a row drawn on that
 * row, and of the whole list above the rows; the Requirements card on the certification's page, which an
 * edit redraws in place; and the page drawn for a person who may not manage certifications.
 */
final class CertificationRequirementsScreensTest extends AdminScreenTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    /** The permissions of a person who manages certifications. */
    private const array MANAGER = ['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create'];

    public function test_the_form_draws_the_certifications_requirements_in_order_with_the_agreements_that_may_be_chosen(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('jack');
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, self::certification('jack', 'Pallet jack', [
            self::agreementRequired('yard', 'Yard rules'), ['type' => 'credential', 'document' => null, 'accepts' => 'badge'], ['type' => 'identityCheck', 'document' => null, 'accepts' => null],
        ]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([
            A::agreement('lift', 1, ['title' => 'Lifting rules']), A::agreement('yard', 2, ['title' => 'Yard rules']), A::agreement('old', 1, ['title' => 'Old rules', 'retiredAt' => A::MOMENT]),
        ]));

        $form = $this->get('/admin/certifications/'.$id.'/edit');

        self::assertAdminPage($form);
        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/documents')[0]['query']['signing'] ?? null, 'The agreements are those that must be signed.');
        $form->assertSee('data-mh-modal-width="full"', false)->assertSee('name="requirementsDrawn" value="1"', false)->assertSee('<legend class="form-label">Requirements</legend>', false);
        $html = self::tidy((string) $form->getContent());
        $this->assertSame(3, substr_count($html, 'data-testid="requirementRow"') - 1, 'Three rows, and the empty one in the template.');
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[type\]".*?<option value="agreement" selected>Agreement signed</option>#s', $html);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]"[^>]*>\s*<option value="">Choose an agreement</option>\s*<option value="'.A::id('lift').'">Lifting rules</option>\s*<option value="'.A::id('yard').'" selected>Yard rules</option>\s*</select>#', $html, 'The agreements by title, those retired left out.');
        $this->assertMatchesRegularExpression('#name="requirements\[1\]\[type\]".*?<option value="credential" selected>Card or badge</option>#s', $html);
        $this->assertMatchesRegularExpression('#name="requirements\[1\]\[accepts\]"[^>]*>\s*<option value="accessCard">Access card</option>\s*<option value="badge" selected>QR badge</option>\s*<option value="either">Either</option>#', $html);
        $this->assertMatchesRegularExpression('#name="requirements\[2\]\[type\]".*?<option value="identityCheck" selected>ID check</option>#s', $html);
        $this->assertStringContainsString('data-mh-shown-when="requirements[2][type]:agreement"', $html, 'Each field is shown for its type.');
        $form->assertSee('+ Add requirement')->assertDontSee('Old rules');
    }

    public function test_a_new_certifications_form_draws_one_empty_row(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));

        $html = self::tidy((string) $this->get('/admin/certifications/new')->assertOk()->getContent());

        $this->assertSame(1, substr_count($html, 'data-testid="requirementRow"') - 1);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]"[^>]*>\s*<option value="" selected>Choose an agreement</option>#', $html);
    }

    public function test_the_form_sends_each_type_with_the_one_field_it_takes_and_leaves_out_an_empty_row(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('jack');
        $this->api->answer('POST', '/api/v1/certifications', 201, self::certification('jack', 'Pallet jack'));
        $this->api->answer('PATCH', '/api/v1/certifications/'.$id, 200, self::certification('jack', 'Pallet jack'));
        $this->api->answer('PATCH', '/api/v1/certifications/'.$id, 200, self::certification('jack', 'Pallet jack'));

        $this->post('/admin/certifications', ['name' => 'Pallet jack', 'idempotencyKey' => str_repeat('c', 32), 'requirementsDrawn' => '1', 'requirements' => [
            0 => ['type' => 'agreement', 'documentId' => '', 'accepts' => 'either'],
            2 => ['type' => 'agreement', 'documentId' => A::id('lift'), 'accepts' => 'either'],
            3 => ['type' => 'identityCheck', 'documentId' => A::id('yard'), 'accepts' => 'badge'],
            7 => ['type' => 'credential', 'documentId' => A::id('yard'), 'accepts' => 'accessCard'],
        ]])->assertRedirect('/admin/certifications/'.$id);
        $this->patch('/admin/certifications/'.$id, ['name' => 'Pallet jack', 'etag' => self::TAG, 'requirementsDrawn' => '1', 'requirements' => [0 => ['type' => 'agreement', 'documentId' => '']]])
            ->assertRedirect('/admin/certifications/'.$id);
        $this->patch('/admin/certifications/'.$id, ['name' => 'Pallet jack', 'etag' => self::TAG])->assertRedirect('/admin/certifications/'.$id);

        $this->assertSame([['type' => 'agreement', 'documentId' => A::id('lift')], ['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'accessCard']],
            $this->api->callsTo('POST', '/api/v1/certifications')[0]['body']['requirements'] ?? null);
        $changes = $this->api->callsTo('PATCH', '/api/v1/certifications/'.$id);
        $this->assertSame([], $changes[0]['body']['requirements'] ?? null, 'A list left with its empty row is sent empty.');
        $this->assertIsArray($changes[1]['body']);
        $this->assertArrayNotHasKey('requirements', $changes[1]['body'], 'A form that drew no rows leaves the list as it is.');
    }

    public function test_add_and_remove_with_script_off_draw_the_form_again_with_a_row_more_or_less_and_save_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $rows = [0 => ['type' => 'agreement', 'documentId' => A::id('lift'), 'accepts' => 'either'], 4 => ['type' => 'identityCheck', 'documentId' => '', 'accepts' => 'either']];

        $this->post('/admin/certifications', ['name' => 'Pallet jack', 'requirementsDrawn' => '1', 'requirements' => $rows, Repeater::FIELD => 'add requirements'])
            ->assertRedirect('/admin/certifications/new');
        $added = self::tidy((string) $this->get('/admin/certifications/new')->assertOk()->getContent());
        $this->post('/admin/certifications', ['name' => 'Pallet jack', 'requirementsDrawn' => '1', 'requirements' => $rows, Repeater::FIELD => 'remove requirements 0'])
            ->assertRedirect('/admin/certifications/new');
        $removed = self::tidy((string) $this->get('/admin/certifications/new')->assertOk()->getContent());

        $this->assertSame(3, substr_count($added, 'data-testid="requirementRow"') - 1);
        $this->assertStringContainsString('name="requirements[5][type]"', $added);
        $this->assertMatchesRegularExpression('#name="requirements\[0\]\[documentId\]".*?<option value="'.A::id('lift').'" selected>Lifting rules</option>#s', $added, 'What was typed stays.');
        $this->assertSame(1, substr_count($removed, 'data-testid="requirementRow"') - 1);
        $this->assertMatchesRegularExpression('#name="requirements\[4\]\[type\]".*?<option value="identityCheck" selected>ID check</option>#s', $removed);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/certifications'));
    }

    public function test_the_servers_refusal_of_a_row_is_drawn_on_that_row_and_of_the_list_above_the_rows_in_its_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('lift', 1, ['title' => 'Lifting rules'])]));
        $this->api->answer('POST', '/api/v1/certifications', 400, A::refusal('malformed', 'Some of what you entered is not right.', [
            'requirements.1.documentId' => 'Each agreement is named once.', 'requirements' => 'An ID check and a credential are each asked once.',
        ]));

        $answer = $this->post('/admin/certifications', ['name' => 'Pallet jack', 'idempotencyKey' => str_repeat('d', 32), 'requirementsDrawn' => '1', 'requirements' => [
            0 => ['type' => 'agreement', 'documentId' => ''],
            2 => ['type' => 'agreement', 'documentId' => A::id('lift')],
            5 => ['type' => 'agreement', 'documentId' => A::id('lift')],
            6 => ['type' => 'identityCheck'],
            8 => ['type' => 'identityCheck'],
        ]]);

        $answer->assertRedirect('/admin/certifications/new');
        $page = $this->get('/admin/certifications/new');
        $page->assertSee('data-testid="refusal"', false)->assertSee('Some of what you entered is not right.');
        $this->assertMatchesRegularExpression('/<select class="form-select is-invalid" id="certification-requirements-1-documentId"/', (string) $page->getContent());
        $page->assertSeeInOrder(['An ID check and a credential are each asked once.', 'name="requirements[0][type]"', 'name="requirements[1][documentId]"', 'Each agreement is named once.', 'name="requirements[2][type]"'], false);
        $this->assertSame(4, substr_count((string) $page->getContent(), 'data-testid="requirementRow"') - 1, 'The rows sent, numbered as the server numbers them.');
    }

    public function test_the_certifications_page_lists_its_requirements_in_a_few_words_or_none(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $id = A::id('jack');
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, self::certification('jack', 'Pallet jack', [
            self::agreementRequired('yard', 'Yard rules'), ['type' => 'identityCheck', 'document' => null, 'accepts' => null], ['type' => 'credential', 'document' => null, 'accepts' => 'either'],
        ]));
        $this->api->answer('GET', '/api/v1/certifications/'.A::id('cart'), 200, self::certification('cart', 'Hand cart'));

        $page = $this->get('/admin/certifications/'.$id);
        $none = $this->get('/admin/certifications/'.A::id('cart'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Requirements', '<li data-testid="certificationRequirement">Agreement signed: Yard rules</li>', '<li data-testid="certificationRequirement">ID check</li>', '<li data-testid="certificationRequirement">Card or badge: Either</li>', 'Required by'], false);
        $this->assertMatchesRegularExpression('#data-testid="editCertification"[^>]*disabled|disabled[^>]*data-testid="editCertification"#', (string) $page->getContent(), 'Edit is drawn disabled for a person who may not manage certifications.');
        $page->assertSee(NoPermission::WORDS);
        $none->assertSee('<p class="mb-0" data-testid="certificationRequirementsNone">None</p>', false);
    }

    public function test_an_edit_saved_in_the_modal_redraws_the_requirements_card_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('jack');
        $page = 'http://localhost/admin/certifications/'.$id;
        $saved = self::certification('jack', 'Pallet jack', [['type' => 'identityCheck', 'document' => null, 'accepts' => null]]);
        $this->api->answer('PATCH', '/api/v1/certifications/'.$id, 200, $saved);

        $this->call('PATCH', '/admin/certifications/'.$id, ['name' => 'Pallet jack', 'etag' => self::TAG, 'requirementsDrawn' => '1', 'requirements' => [0 => ['type' => 'identityCheck']]], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->api->answer('GET', '/api/v1/certifications/'.$id, 200, $saved);
        $after = $this->get($page, InPlace::read(ShowCertification::EDITED))->assertOk();

        $parts = InPlace::parts((string) $after->getContent(), ShowCertification::EDITED);
        $this->assertStringContainsString('<li data-testid="certificationRequirement">ID check</li>', $parts['certificationRequirementsCard']);
    }

    /**
     * A certification as the API answers it, with its requirements: granted by hand, managed from no area,
     * never expiring.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  list<array<string, mixed>>  $requirements  Its requirements, in order.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, array $requirements = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r5f753309a82514f533539bfaa73dbe5f"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => $requirements, 'retiredAt' => null, 'createdAt' => PlaceScreensTest::moment(), 'updatedAt' => PlaceScreensTest::moment(),
        ];
    }

    /**
     * A page's markup with the spaces Blade leaves before a tag's end taken out: `<option value="" >`
     * reads `<option value="">`.
     *
     * @param  string  $html  The page.
     */
    private static function tidy(string $html): string
    {
        return (string) preg_replace('/\s+>/', '>', $html);
    }

    /**
     * A requirement of an agreement signed, as a certification's answer gives it.
     *
     * @param  string  $word  The word its document's id is made from.
     * @param  string  $title  The agreement's title.
     * @return array<string, mixed>
     */
    private static function agreementRequired(string $word, string $title): array
    {
        return ['type' => 'agreement', 'document' => ['id' => A::id($word), 'etag' => '"r2b1f0c9d8e7a6b5c4d3e2f1a0b9c8d7e"', 'title' => $title, 'mustBeSigned' => true, 'linkAddress' => null], 'accepts' => null];
    }
}
