<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\IdempotencyKeys;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin screens for the categories of event (docs/design.md EVT-29): the list, a table that
 * stacks on a phone, with an empty state that says what to do; New and Rename, each a form's own page
 * that the list opens in a modal; Retire behind the "are you sure" box; the API's refusals in its words;
 * and what changes a category drawn disabled for a person who does not manage them, though the list is
 * public and anyone signed in reads it.
 */
final class EventCategoriesScreensTest extends AdminScreenTestCase
{
    /** The categories' path at the API. */
    private const string CATEGORIES = '/api/v1/eventCategories';

    /** The header the modal's script sends. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    /** An idempotency key as a form's page draws one. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /**
     * A category as the API answers it, made, renamed or retired.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function category(string $word, string $name): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        return ['id' => A::id($word), 'etag' => '"r45e31f1dc70ebe9c95bcf4bb3ddb7bfe"', 'name' => $name, 'retiredAt' => null, 'createdAt' => $now, 'updatedAt' => $now];
    }

    /**
     * A category as the public list answers it: its id and its name.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array{id: string, etag: string, name: string}
     */
    private static function heading(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r45e31f1dc70ebe9c95bcf4bb3ddb7bfe"', 'name' => $name];
    }

    /**
     * A person who keeps the categories: who manages them.
     */
    private function signInKeepingCategories(): void
    {
        $this->signInHolding(['events.eventCategory.create', 'events.eventCategory.delete', 'events.eventCategory.edit']);
    }

    public function test_the_categories_are_a_table_with_new_rename_and_retire_for_a_person_who_manages_them(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('first', 'Sample category one'), self::heading('second', 'Sample category two')], 'categoriesNext'));

        $page = $this->get('/admin/eventCategories');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Event categories');
        $page->assertSee('A category groups events on the calendar, and a person can pick one to see only those. An event can be in several.');
        $page->assertSeeInOrder(['Sample category one', 'Sample category two']);
        $page->assertSee('<td data-label="Name">Sample category one</td>', false);
        $page->assertSee('href="http://localhost/admin/eventCategories/new" data-mh-modal data-mh-target="categoriesList" data-testid="newCategory">New category</a>', false);
        $page->assertSee('href="http://localhost/admin/eventCategories/'.A::id('first').'/rename" data-mh-modal="" data-mh-target="categoriesList" data-testid="renameCategory">Rename</a>', false);
        $page->assertSee('<summary class="btn btn-outline-danger btn-sm">Delete</summary>', false);
        $page->assertSee('Delete Sample category two?')->assertSee('It is kept in the history and can no longer be used. Events in it keep it, and the calendar no longer offers it as a choice.');
        $page->assertSee('action="http://localhost/admin/eventCategories/'.A::id('second').'"', false)->assertSee('name="_method" value="DELETE"', false);
        $page->assertSee('href="http://localhost/admin/eventCategories?cursor=categoriesNext"', false);
        $page->assertDontSee('apacity');
    }

    public function test_a_person_who_does_not_manage_the_categories_is_offered_the_public_list_with_what_changes_one_disabled(): void
    {
        $this->signInHolding(['events.course.view']);
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('first', 'Sample category one')]));

        $page = $this->get('/admin/eventCategories');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Courses');
        self::assertMenuOffers($page, 'Event categories');
        $page->assertSee('<td data-label="Name">Sample category one</td>', false);
        foreach (['newCategory', 'renameCategory', 'retireCategory'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertDontSee('data-mh-modal=""', false)->assertDontSee('href="http://localhost/admin/eventCategories/new"', false)->assertDontSee('data-mh-confirm-action', false);
    }

    public function test_the_list_drawn_without_the_permission_to_manage_leaves_out_no_control(): void
    {
        foreach ([[self::heading('first', 'Sample category one')], []] as $categories) {
            $this->assertControlsDisabledNotLeftOut('/admin/eventCategories', [PermissionKey::EventsCourseView], function () use ($categories): void {
                $this->api->answer('GET', self::CATEGORIES, 200, A::list($categories));
            });
        }
    }

    public function test_an_empty_list_tells_a_person_who_manages_categories_to_add_the_first(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([]));

        $page = $this->get('/admin/eventCategories');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noCategories"', false)->assertSee('No category yet. Add the first one, and events can be put in it.');
        $page->assertSee('href="http://localhost/admin/eventCategories/new" data-mh-modal data-mh-target="categoriesList" data-testid="newCategoryEmpty">New category</a>', false);
        $page->assertDontSee('<table', false);
    }

    public function test_an_empty_list_draws_new_category_disabled_for_a_person_who_does_not_manage_them(): void
    {
        $this->signInHolding(['events.course.view']);
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([]));

        $page = $this->get('/admin/eventCategories');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noCategories"', false)->assertSee('No category yet. Add the first one, and events can be put in it.');
        self::assertControlDisabled($page, 'newCategoryEmpty');
    }

    public function test_the_new_categorys_form_is_a_modals_page_that_asks_the_name_alone_and_carries_a_key(): void
    {
        $this->signInKeepingCategories();

        $page = $this->get('/admin/eventCategories/new', self::FROM_MODAL);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'));
        $page->assertSee('data-mh-modal-title="New category"', false)->assertSee('data-testid="categoryForm"', false)->assertSee('>Add the category</button>', false);
        $page->assertSee('<a class="btn btn-link" href="http://localhost/admin/eventCategories" data-mh-modal-close>Cancel</a>', false);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', $html);
        preg_match('#<form class="mh-modal__form".*?</form>#s', $html, $form);
        $this->assertSame(1, preg_match_all('#<(input|select|textarea)\b(?![^>]*type="hidden")#', $form[0] ?? ''), 'The form asks the name and nothing else.');
        $page->assertSee('id="category-name" name="name"', false)->assertDontSee('apacity');
    }

    public function test_a_new_category_is_sent_with_its_key_and_the_list_says_it_was_added(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('POST', self::CATEGORIES, 201, self::category('made', 'Sample category three'));

        $this->post('/admin/eventCategories', ['name' => 'Sample category three', IdempotencyKeys::FIELD => self::KEY])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/eventCategories')->assertSessionHas(AdminFeedback::DONE, 'The category was added.');

        $sent = $this->api->callsTo('POST', self::CATEGORIES);
        $this->assertCount(1, $sent);
        $this->assertSame(['name' => 'Sample category three'], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_a_form_sent_twice_sends_one_key_so_the_api_makes_one_category(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('POST', self::CATEGORIES, 201, self::category('made', 'Sample category three'));

        $this->post('/admin/eventCategories', ['name' => 'Sample category three', IdempotencyKeys::FIELD => self::KEY])->assertStatus(303);
        $this->post('/admin/eventCategories', ['name' => 'Sample category three', IdempotencyKeys::FIELD => self::KEY])->assertStatus(303);

        $sent = $this->api->callsTo('POST', self::CATEGORIES);
        $this->assertCount(2, $sent);
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $sent), 'Both carry the one key, and the API answers the second with the first category.');
    }

    public function test_after_an_answer_whose_outcome_is_not_known_the_form_carries_the_same_key_again(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('POST', self::CATEGORIES, 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));

        $this->post('/admin/eventCategories', ['name' => 'Sample category three', IdempotencyKeys::FIELD => self::KEY])->assertRedirect('http://localhost/admin/eventCategories/new');
        $again = $this->get('/admin/eventCategories/new');

        $again->assertSee('value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.');
    }

    public function test_a_refused_name_is_drawn_in_the_modal_on_its_field_in_the_apis_words_with_what_was_typed(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('POST', self::CATEGORIES, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the category a name of at most 200 characters.']));
        $long = str_repeat('Category ', 26);

        $this->from('/admin/eventCategories')->post('/admin/eventCategories', ['name' => $long, IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/eventCategories/new');
        $again = $this->get('/admin/eventCategories/new', self::FROM_MODAL);

        $again->assertOk()->assertSee('data-mh-modal-refusal', false)->assertSee('Some of what was entered needs another look.')->assertSee('Give the category a name of at most 200 characters.');
        $again->assertDontSee('A developer\'s message the page never shows.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="category-name"/', (string) $again->getContent());
        $again->assertSee('value="'.e($long).'"', false);
    }

    public function test_a_category_saved_from_the_modal_closes_it_and_the_list_is_drawn_again(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('POST', self::CATEGORIES, 201, self::category('made', 'Sample category three'));

        $this->from('/admin/eventCategories')->post('/admin/eventCategories', ['name' => 'Sample category three', IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/eventCategories');
    }

    public function test_the_rename_form_starts_with_the_name_the_list_gives_found_on_a_later_page(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('first', 'Sample category one')], 'later'));
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('second', 'Sample category two')]));

        $page = $this->get('/admin/eventCategories/'.A::id('second').'/rename', self::FROM_MODAL);

        self::assertAdminPage($page);
        $page->assertSee('data-mh-modal-title="Rename the category"', false)->assertSee('Now called Sample category two. Events in it show the new name.');
        $page->assertSee('id="rename-name" name="name"', false)->assertSee('value="Sample category two"', false)->assertSee('name="_method" value="PATCH"', false);
        $page->assertSee('action="http://localhost/admin/eventCategories/'.A::id('second').'"', false)->assertSee('>Save the name</button>', false);
        $calls = $this->api->callsTo('GET', self::CATEGORIES);
        $this->assertCount(2, $calls);
        $this->assertSame(['cursor' => 'later', 'limit' => '200'], $calls[1]['query']);
    }

    public function test_the_rename_form_of_a_category_on_no_page_is_not_found(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('first', 'Sample category one')]));

        $this->get('/admin/eventCategories/'.A::id('gone').'/rename')->assertNotFound();
    }

    public function test_a_rename_sends_the_new_name_and_the_list_says_so(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('PATCH', self::CATEGORIES.'/'.A::id('first'), 200, self::heading('first', 'Sample category nine'));

        $this->patch('/admin/eventCategories/'.A::id('first'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'name' => 'Sample category nine'])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/eventCategories')->assertSessionHas(AdminFeedback::DONE, 'The category was renamed.');

        $this->assertSame(['name' => 'Sample category nine'], $this->api->callsTo('PATCH', self::CATEGORIES.'/'.A::id('first'))[0]['body']);
    }

    public function test_a_refused_rename_goes_back_to_its_form_with_the_apis_words_and_the_name_typed(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('PATCH', self::CATEGORIES.'/'.A::id('first'), 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the category a name.']));
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('first', 'Sample category one')]));

        $this->from('/admin/eventCategories')->patch('/admin/eventCategories/'.A::id('first'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'name' => 'Sample category typed'], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/eventCategories/'.A::id('first').'/rename');
        $again = $this->get('/admin/eventCategories/'.A::id('first').'/rename', self::FROM_MODAL);

        $again->assertSee('data-mh-modal-refusal', false)->assertSee('Give the category a name.')->assertDontSee('A developer\'s message the page never shows.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="rename-name"/', (string) $again->getContent());
        $again->assertSee('value="Sample category typed"', false)->assertDontSee('value="Sample category one"', false);
    }

    public function test_rename_sends_the_tag_of_the_categorys_row_and_a_change_made_since_is_drawn_on_its_form_with_the_category_as_it_stands(): void
    {
        $this->signInKeepingCategories();
        $drawn = self::heading('first', 'Sample category one');
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([$drawn]));
        $this->api->answer('PATCH', self::CATEGORIES.'/'.A::id('first'), 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([[...self::heading('first', 'Renamed since'), 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"']]));
        $form = '/admin/eventCategories/'.A::id('first').'/rename';

        $before = (string) $this->get($form, self::FROM_MODAL)->assertOk()->getContent();
        $this->from($form)->patch('/admin/eventCategories/'.A::id('first'), ['etag' => $drawn['etag'], 'name' => 'Sample category typed'], self::FROM_MODAL)->assertRedirect('http://localhost'.$form);
        $after = (string) $this->get($form, self::FROM_MODAL)->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('PATCH', self::CATEGORIES.'/'.A::id('first'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, $after, 'The form keeps the tag it was sent with until the category is opened again.');
        $this->assertStringContainsString('Now called Renamed since.', $after, 'The form is drawn from the category as it stands.');
    }

    public function test_retiring_sends_the_retire_and_the_list_says_events_keep_the_name(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('DELETE', self::CATEGORIES.'/'.A::id('first'), 200, ['retiredAt' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z')] + self::category('first', 'Sample category one'));
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([]));

        $this->from('/admin/eventCategories')->delete('/admin/eventCategories/'.A::id('first'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])
            ->assertRedirect('http://localhost/admin/eventCategories')->assertSessionHas(AdminFeedback::DONE, 'The category was deleted. Events in it keep it.');
        $this->assertCount(1, $this->api->callsTo('DELETE', self::CATEGORIES.'/'.A::id('first')));
        $this->get('/admin/eventCategories')->assertSee('The category was deleted. Events in it keep it.');
    }

    public function test_a_refused_retire_is_shown_at_the_top_of_the_list_in_the_apis_words(): void
    {
        $this->signInKeepingCategories();
        $this->api->answer('DELETE', self::CATEGORIES.'/'.A::id('first'), 404, A::refusal('notFound', 'That category was not found.'));
        $this->api->answer('GET', self::CATEGORIES, 200, A::list([self::heading('second', 'Sample category two')]));

        $this->from('/admin/eventCategories')->delete('/admin/eventCategories/'.A::id('first'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertRedirect('http://localhost/admin/eventCategories');
        $page = $this->get('/admin/eventCategories');

        $page->assertSee('data-testid="refusal"', false)->assertSee('That category was not found.')->assertDontSee('A developer\'s message the page never shows.');
        $this->assertStringContainsString('data-testid="retireRefused"', InPlace::part((string) $page->getContent(), 'categoriesList'), 'The refusal is drawn inside the list Delete redraws.');
    }

    public function test_delete_and_the_saves_of_new_and_rename_redraw_the_list_in_place(): void
    {
        $this->signInKeepingCategories();
        $list = 'http://localhost/admin/eventCategories';
        $this->api->answer('DELETE', self::CATEGORIES.'/'.A::id('first'), 200, ['retiredAt' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z')] + self::category('first', 'Sample category one'));
        $this->api->answer('PATCH', self::CATEGORIES.'/'.A::id('second'), 200, self::heading('second', 'Sample category renamed'));
        $this->api->fallback('GET', self::CATEGORIES, 200, A::list([self::heading('second', 'Sample category renamed')]));

        $this->call('DELETE', $list.'/'.A::id('first'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed('categoriesList', $list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $list);
        $html = (string) $this->get($list, InPlace::read('categoriesList'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Sample category one', InPlace::part($html, 'categoriesList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The category was deleted. Events in it keep it.</div>', $html);

        $this->call('PATCH', $list.'/'.A::id('second'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'name' => 'Sample category renamed'], [], [], InPlace::fromModal($list))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $list);
        $this->assertStringContainsString('Sample category renamed', InPlace::part((string) $this->get($list, InPlace::read('categoriesList'))->getContent(), 'categoriesList'));
    }
}
