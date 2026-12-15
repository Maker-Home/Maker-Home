<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers as Levels;

/**
 * The tax class of a general event's seat and of its materials fee on the form that changes the event
 * (docs/design.md PAY-67, setEventTaxClass): drawn only while a class of the tax table is taxed, disabled
 * for a person who may not set it, chosen as the event has it, set before the other changes only where the
 * class chosen is not the one drawn, with the tag the form was drawn with and the advice, and refused beside
 * its field in the server's words. A class asks none: its lines are its course's.
 */
final class EventTaxClassFormsTest extends EventsScreenTestCase
{
    /** The event's tag as the change form reads it. */
    private const string READ_TAG = '"r651ecfa386656a77dbb83b11590b8f72"';

    /** The event's tag as changeEvent answers it, once changed. */
    private const string CHANGED_TAG = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The event's tag as the write of a line's class answers it. */
    private const string READ_AGAIN_TAG = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The event's tag as createEvent answers it. */
    private const string CREATED_TAG = '"r5c4b3a29180f7e6d5c4b3a2918070605"';

    /** The second pricing level's id. */
    private const string SECOND_LEVEL = 'LevelLevelLevelLevel02';

    /** The idempotency key the form that makes an event carries. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The values the change form of the general event below is drawn with. */
    private const array DRAWN = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
        'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'pricingLevels' => '',
        'agreementsAsked' => '1', 'note' => '', 'taxClasses' => ['classSeat' => '', 'materialsFee' => 'supplies']];

    /**
     * A general event whose materials fee is set apart in Supplies, as readEvent answers it.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over these.
     * @return array<string, mixed>
     */
    private static function general(array $managed = []): array
    {
        return self::managed(['taxClasses' => [['lineType' => 'materialsFee', 'taxClassKey' => 'supplies']], ...$managed],
            ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening']);
    }

    /**
     * The tax table with Goods, not taxed, and Supplies, taxed; or with Goods alone, not taxed.
     *
     * @param  bool  $taxed  Whether a class of it is taxed.
     * @return array<string, mixed>
     */
    private static function table(bool $taxed = true): array
    {
        return ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => $taxed ? [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])] : [B::taxClass()], 'lineTypes' => []];
    }

    /**
     * The change form as the browser sends it, drawn from the general event.
     *
     * @param  array<string, mixed>  $typed  Fields typed over the values drawn.
     * @return array<string, mixed>
     */
    private static function changeForm(array $typed = []): array
    {
        return [...self::DRAWN, 'categoryIds' => [self::CATEGORY], 'drawn' => self::DRAWN, 'etag' => self::READ_TAG, ...$typed];
    }

    /**
     * Sign in an admin who manages and reads every event and keeps the tax table.
     */
    private function managing(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
    }

    /**
     * The calls that change something, in the order they were sent.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    /**
     * The form that makes a general event as the browser sends it.
     *
     * @param  array<string, mixed>  $typed  Fields typed over the defaults.
     * @return array<string, mixed>
     */
    private static function newForm(array $typed = []): array
    {
        return [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Open evening', 'registration' => 'none', 'taxClasses' => ['classSeat' => '', 'materialsFee' => ''], 'advisedBy' => '', ...$typed];
    }

    /**
     * The new general event as createEvent answers it, with its own tag and no line set apart.
     *
     * @return array<string, mixed>
     */
    private static function created(): array
    {
        return self::general(['etag' => self::CREATED_TAG, 'taxClasses' => []]);
    }

    public function test_the_fields_are_drawn_after_the_materials_fee_with_a_taxed_class_and_chosen_as_the_event_has_them(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['Materials fee', 'Tax class of the seat', 'As class seats', 'Goods (not taxed)', 'Supplies',
            'Tax class of the materials fee', 'As materials fees', 'Goods (not taxed)', 'Supplies', 'Advised by', 'Seats']);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/name="taxClasses\[classSeat\]"[^>]*>\s*<option value="" selected>As class seats/', $html);
        $this->assertMatchesRegularExpression('/name="taxClasses\[materialsFee\]".*?<option value="supplies" selected>Supplies</s', $html);
        $this->assertStringContainsString('name="etag" value="'.e(self::READ_TAG).'"', $html, 'The form carries the event\'s tag as it was read.');
        $this->assertDoesNotMatchRegularExpression('/<select [^>]*name="taxClasses\[classSeat\]"[^>]*disabled/', $html);
    }

    public function test_while_no_class_is_taxed_the_form_draws_no_tax_field(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table(false));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('Materials fee')->assertDontSee('Tax class of the seat')->assertDontSee('name="advisedBy"', false)->assertDontSee('data-testid="eventTaxClassFields"', false);
    }

    public function test_a_person_who_may_not_set_the_classes_is_drawn_them_disabled_with_the_kits_words(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\[classSeat\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\[materialsFee\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*disabled/', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant', 'note' => 'Bring gloves.']))
            ->assertSessionHas('admin.refusal.message', NoPermission::WORDS);
        $this->assertSame([], $this->changes(), 'Tax classes posted by a person who may not set them are answered as their disabled selects, and nothing is sent.');
    }

    public function test_the_tables_refusal_is_drawn_in_the_fields_place(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/taxTable', 503, self::refused('unavailable', 'The tax table could not be read. Try again in a minute.'));

        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('The tax table could not be read. Try again in a minute.')->assertDontSee('Tax class of the seat');
    }

    public function test_a_classs_forms_draw_no_tax_field_read_no_table_and_set_none(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertDontSee('Tax class of the seat')->assertDontSee('name="taxClasses', false);
        $this->get('/admin/events/new?course='.self::COURSE)->assertOk()->assertDontSee('name="taxClasses', false);
        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies']])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/taxTable'));
        $this->assertSame(['POST /api/v1/events'], $this->changes(), 'A class\'s lines are its course\'s: none is set on it.');
    }

    public function test_a_save_that_changes_one_line_sets_that_one_first_with_the_tag_the_form_was_drawn_with_and_the_advice_and_the_facts_with_the_tag_it_answered(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::READ_AGAIN_TAG]));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['note' => 'Bring shoes.', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant']))
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event saved');

        $calls = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass');
        $this->assertCount(1, $calls);
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant'], $calls[0]['body']);
        $this->assertSame(self::READ_TAG, $calls[0]['headers']['If-Match'], 'The tag is the one the form was drawn with, sent before anything else is saved.');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
        $this->assertSame(self::READ_AGAIN_TAG, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['headers']['If-Match'] ?? null, 'The facts go with the tag the line\'s write answered.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT), 'Nothing is read again for a tag.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_class_changed_alone_goes_with_the_tag_the_form_was_drawn_with_and_a_second_line_with_the_tag_the_first_answered(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 200, self::general(['etag' => self::READ_AGAIN_TAG]));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => '']]))
            ->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
        $seat = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass');
        $fee = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass');
        $this->assertSame(self::READ_TAG, $seat[0]['headers']['If-Match']);
        $this->assertSame(['taxClassKey' => null], $fee[0]['body']);
        $this->assertSame(self::CHANGED_TAG, $fee[0]['headers']['If-Match']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT), 'Nothing is read again for a tag.');
    }

    public function test_an_event_with_several_levels_draws_each_levels_lines_and_sets_a_line_changed_with_its_level(): void
    {
        $this->managing();
        $this->scriptChoices();
        $levels = [Levels::level(Levels::ID, 'Regular', null), Levels::level(self::SECOND_LEVEL, 'VIP', null)];
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['pricingLevels' => $levels,
            'taxClasses' => [['lineType' => 'materialsFee', 'taxClassKey' => 'supplies', 'pricingLevelId' => self::SECOND_LEVEL]]]));
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-testid="taxClassLevel"'));
        $this->assertMatchesRegularExpression('/name="taxClasses\[levels\]\['.self::SECOND_LEVEL.'\]\[materialsFee\]".*?<option value="supplies" selected>Supplies</s', $html);
        $this->assertStringNotContainsString('name="taxClasses[classSeat]"', $html, 'The lines are asked level by level alone.');
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::CHANGED_TAG]));
        $drawn = [...self::DRAWN, 'taxClasses' => ['levels' => [Levels::ID => ['classSeat' => '', 'materialsFee' => ''], self::SECOND_LEVEL => ['classSeat' => '', 'materialsFee' => 'supplies']]]];

        $this->patch('/admin/events/'.self::EVENT, [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::READ_TAG,
            'taxClasses' => ['levels' => [Levels::ID => ['classSeat' => 'supplies', 'materialsFee' => ''], self::SECOND_LEVEL => ['classSeat' => '', 'materialsFee' => 'supplies']]], 'advisedBy' => 'The accountant'])
            ->assertSessionHas('admin.done', 'Event saved');

        $calls = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass');
        $this->assertCount(1, $calls, 'Only the line chosen otherwise is set.');
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant', 'pricingLevelId' => Levels::ID], $calls[0]['body']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_seats_limited_both_on_the_event_and_on_its_levels_are_refused_beside_the_seats(): void
    {
        $this->managing();
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $words = 'You can\'t limit the seats both here and on the options. Clear the seats, or each option\'s number.';
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 400, self::refused('invalidArgument', 'The seats are limited twice.', ['seats' => $words]));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['seats' => '9']))->assertRedirect('/admin/events/'.self::EVENT);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->getContent();
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="eventFacts-seats" name="seats"/', $html, 'The words are beside the seats.');
        $this->assertStringContainsString('<div class="invalid-feedback" id="eventFacts-seats-error">'.e($words).'</div>', $html);
    }

    public function test_a_save_that_changes_no_class_sends_none(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['note' => 'Bring shoes.', 'advisedBy' => 'The accountant']))->assertSessionHas('admin.done', 'Event saved');
        $this->patch('/admin/events/'.self::EVENT, self::changeForm())->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_refused_class_is_drawn_beside_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 400,
            self::refused('invalidArgument', 'Say who advised a taxed class.', ['taxClassKey' => 'Supplies is taxed: say who advised it.']));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies']]))->assertRedirect('/admin/events/'.self::EVENT);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertSee('Say who advised a taxed class.')->assertSee('Supplies is taxed: say who advised it.')->getContent();
        $this->assertMatchesRegularExpression('/<select class="[^"]*is-invalid[^"]*" id="eventFacts-taxClasses-classSeat".*?<option value="supplies" selected>Supplies</s', $html, 'The refusal is beside the seat\'s field, with the class chosen put back.');
        $this->assertDoesNotMatchRegularExpression('/is-invalid[^"]*" id="eventFacts-taxClasses-materialsFee"/', $html);
    }

    public function test_a_save_over_a_version_changed_since_keeps_the_tag_it_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 412, self::refused('changedSinceRead', 'Someone changed this event since you opened it. Open it again, then save.'));

        $this->patch('/admin/events/'.self::EVENT, self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]))->assertRedirect('/admin/events/'.self::EVENT);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertSee('Someone changed this event since you opened it.')->getContent();
        $this->assertStringContainsString('name="etag" value="'.e(self::READ_TAG).'"', $html);
        $this->assertStringContainsString('data-testid="typedKept">What you typed is kept here.', $html, 'Every later Save is refused the same way, so the page says what was typed is kept and what to do.');
        $this->assertStringContainsString('href="http://localhost/admin/events/'.self::EVENT.'" target="_blank" rel="noopener" data-testid="openCurrentVersion">Open the current version</a>', $html);
    }

    public function test_the_reauthentication_is_asked_over_the_form_and_its_answer_sends_the_form_again(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $from = '/admin/events/'.self::EVENT;
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());
        $typed = array_diff_key(self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]), ['private' => true, 'registration' => true, 'seats' => true, 'guestLimit' => true, 'agreementsAsked' => true, 'note' => true]);

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::READ_AGAIN_TAG]), $from, 'PATCH', '/admin/events/'.self::EVENT,
            $typed, 'setEventTaxClass', ['eventId' => self::EVENT, 'lineType' => 'classSeat']);

        $again->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event saved');
        $this->assertCount(2, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
    }

    public function test_after_the_dialog_the_page_keeps_the_search_it_was_stepped_through(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $kept = ['from' => '/admin/search/events?words=evening', 'at' => '2'];
        $opened = '/admin/events/'.self::EVENT.'?'.http_build_query($kept);
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, self::general());
        $typed = array_diff_key(self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]), ['private' => true, 'registration' => true, 'seats' => true, 'guestLimit' => true, 'agreementsAsked' => true, 'note' => true]);

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::READ_AGAIN_TAG]), $opened, 'PATCH', '/admin/events/'.self::EVENT,
            $kept + $typed, 'setEventTaxClass', ['eventId' => self::EVENT, 'lineType' => 'classSeat']);

        $again->assertRedirect('http://localhost'.$opened);
    }

    public function test_a_dialog_canceled_brings_the_page_back_with_what_was_typed_and_sends_nothing(): void
    {
        $this->managing();
        $this->scriptChoices();
        $page = '/admin/events/'.self::EVENT;
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from($page)->patch($page, self::changeForm(['title' => 'Typed evening', 'taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]))->assertRedirect($page);
        $state = session(Reauthentications::DIALOG_KEY)['state'] ?? null;
        $this->assertIsString($state, 'The page draws the dialog.');
        $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect($page);

        $html = (string) $this->get($page)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="confirmDialog"', $html);
        $this->assertStringContainsString('value="Typed evening"', $html, 'What was typed comes back.');
        $this->assertMatchesRegularExpression('/id="eventFacts-taxClasses-classSeat".*?<option value="goods" selected>/s', $html);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'eventHead'), 'The head holds the changes not saved.');
        $this->assertStringContainsString('name="etag" value="'.e(self::READ_TAG).'"', $html, 'The tag it was sent with is kept.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'), 'Nothing is sent again.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT));
    }

    public function test_the_new_form_draws_the_fields_at_the_classes_of_their_types_where_a_class_is_taxed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSeeInOrder(['Pricing levels and seats', 'Materials fee', 'Seats', 'Total seats, all levels together', 'Tax class of the seat', 'As class seats', 'Supplies', 'Tax class of the materials fee', 'As materials fees', 'Supplies', 'Advised by']);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/name="pricingLevels\[__place__\]\[taxClasses\]\[classSeat\]"[^>]*>\s*<option value="" selected>As class seats/', $html);
        $this->assertMatchesRegularExpression('/name="pricingLevels\[__place__\]\[taxClasses\]\[materialsFee\]"[^>]*>\s*<option value="" selected>As materials fees/', $html);
        $this->assertDoesNotMatchRegularExpression('/<select [^>]*name="pricingLevels\[__place__\]\[taxClasses\]\[classSeat\]"[^>]*disabled/', $html);
    }

    public function test_the_new_form_draws_no_tax_field_while_no_class_is_taxed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table(false));

        $this->get('/admin/events/new')->assertOk()->assertSee('Materials fee')->assertDontSee('Tax class of the seat')->assertDontSee('name="advisedBy"', false);
    }

    public function test_the_new_form_draws_the_fields_disabled_with_the_kits_words_for_a_person_who_may_not_set_them(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select [^>]*name="pricingLevels\[__place__\]\[taxClasses\]\[classSeat\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<select [^>]*name="pricingLevels\[__place__\]\[taxClasses\]\[materialsFee\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*disabled/', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);
    }

    public function test_duplicate_starts_each_line_as_the_event_started_from_has_it_and_advised_by_empty(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/events/new?from='.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="taxClasses\[classSeat\]"[^>]*>\s*<option value="" selected>As class seats/', $html);
        $this->assertMatchesRegularExpression('/name="taxClasses\[materialsFee\]".*?<option value="supplies" selected>Supplies</s', $html);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*value=""/', $html);
    }

    public function test_a_viewers_duplicate_draws_each_line_at_the_class_of_its_type_and_create_sets_none(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->respond('POST', '/api/v1/events', 201, self::created());

        $html = (string) $this->get('/admin/events/new?from='.self::EVENT)->assertOk()->getContent();
        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'fromEventId' => self::EVENT, 'courseId' => 'none'])->assertSessionMissing('admin.done');

        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\\[materialsFee\\]"[^>]*disabled[^>]*>\\s*<option value="" selected>As materials fees/', $html, 'The new event takes the class of the type, so that is what is drawn.');
        $this->assertSame(['POST /api/v1/events'], $this->changes());
    }

    public function test_create_sets_each_line_chosen_apart_seat_first_with_the_creations_tag_and_the_advice_before_the_picture(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('POST', '/api/v1/events', 201, self::created());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::created());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::CHANGED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 200, self::general(['etag' => self::READ_AGAIN_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies'], ['lineType' => 'materialsFee', 'taxClassKey' => 'goods']]]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 200, self::general(['etag' => self::READ_AGAIN_TAG]));

        $this->post('/admin/events', self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods'], 'advisedBy' => 'The accountant',
            'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\nsample")]))
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/events', 'PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 'PUT /api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass',
            'PUT /api/v1/events/'.self::EVENT.'/picture'], $this->changes());
        $seat = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass')[0];
        $fee = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass')[0];
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant'], $seat['body']);
        $this->assertSame(self::CREATED_TAG, $seat['headers']['If-Match'], 'The first line goes with the tag the creation answered.');
        $this->assertSame(['taxClassKey' => 'goods', 'advisedBy' => 'The accountant'], $fee['body']);
        $this->assertSame(self::CHANGED_TAG, $fee['headers']['If-Match'], 'The second goes with the tag the first answered.');
        $this->assertSame(self::READ_AGAIN_TAG, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/picture')[0]['headers']['If-Match'] ?? null, 'The picture goes with the tag the last line answered.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT), 'The event is read once, to compare its lines, and never again for a tag.');
    }

    public function test_create_with_several_levels_sets_each_levels_lines_as_its_row_chose_them(): void
    {
        $this->managing();
        $this->api->respond('POST', '/api/v1/events', 201, self::created());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CREATED_TAG, 'taxClasses' => [], 'pricingLevels' => [Levels::level(Levels::ID, 'Regular', null), Levels::level(self::SECOND_LEVEL, 'VIP', null)]]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::CHANGED_TAG]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 200, self::general(['etag' => self::CHANGED_TAG]));

        $this->post('/admin/events', self::newForm(['taxClasses' => [], 'pricingLevels' => [['name' => 'Regular', 'memberPrice' => '10', 'taxClasses' => ['classSeat' => '', 'materialsFee' => '']], ['name' => 'VIP', 'memberPrice' => '20', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods']]], 'advisedBy' => 'The accountant']))
            ->assertSessionMissing('admin.done');

        $seat = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass');
        $fee = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass');
        $this->assertSame([['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant', 'pricingLevelId' => self::SECOND_LEVEL]], array_column($seat, 'body'), 'The second row\'s seat is set on the second level alone.');
        $this->assertSame([['taxClassKey' => 'goods', 'advisedBy' => 'The accountant', 'pricingLevelId' => self::SECOND_LEVEL]], array_column($fee, 'body'));
    }

    public function test_create_sets_no_line_left_at_the_class_of_its_type(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $this->api->respond('POST', '/api/v1/events', 201, self::created());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::created());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 200, self::general(['etag' => self::CHANGED_TAG]));

        $this->post('/admin/events', self::newForm(['taxClasses' => ['classSeat' => '', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant']))
            ->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/events', 'PUT /api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'], $this->changes());
        $this->assertSame(self::CREATED_TAG, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass')[0]['headers']['If-Match']);
    }

    public function test_classes_chosen_anyway_by_a_person_who_may_not_set_them_make_no_event_and_say_so_in_the_kits_words(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxTableView);

        $this->post('/admin/events', self::newForm(['pricingLevels' => [['memberPrice' => '10', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => '']]]]))->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'Nothing is sent: the event is not made without the classes chosen.');
    }

    public function test_a_class_refused_after_the_event_is_made_goes_on_to_the_event_with_a_notice_that_stays_and_still_sends_the_picture(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('POST', '/api/v1/events', 201, self::created());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 400, self::refused('invalidArgument', 'Say who advised a taxed class.', ['taxClassKey' => 'Supplies is taxed: say who advised it.']));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 422, self::refused('fileRefused', 'This file is not a picture that can be used.'));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::created());

        $this->post('/admin/events', self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'],
            'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\nsample")]))
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/events', 'PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 'PUT /api/v1/events/'.self::EVENT.'/picture'], $this->changes(),
            'The event stands, no later line is set, and the picture is still sent.');
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $page->assertSee('data-testid="taxClassesNotSaved">The event was created. Its tax classes were not saved: Say who advised a taxed class. Set them on its page.</div>', false);
        $page->assertSee('data-testid="pictureNotSaved">', false);
    }

    public function test_a_second_press_of_create_sends_the_same_key_and_sets_no_line_the_first_press_set(): void
    {
        $this->managing();
        $this->api->fallback('POST', '/api/v1/events', 201, self::created());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::created());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::CHANGED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 200, self::general(['etag' => self::READ_AGAIN_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies'], ['lineType' => 'materialsFee', 'taxClassKey' => 'goods']]]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::READ_AGAIN_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies'], ['lineType' => 'materialsFee', 'taxClassKey' => 'goods']]]));
        $form = self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods']]);

        $this->post('/admin/events', $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $this->post('/admin/events', $form)->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionMissing('admin.done')->assertSessionMissing('admin.kept.eventTaxClassesNotSaved');

        $made = $this->api->callsTo('POST', '/api/v1/events');
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $made), 'Both presses carry the form\'s one key, which the server answers once.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'), 'The second press sets no line the first set.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_second_press_after_a_first_that_set_the_seat_alone_sends_the_fee_alone_with_the_creations_tag_and_says_where_it_is_refused(): void
    {
        $this->managing();
        $this->api->respond('POST', '/api/v1/events', 201, self::created());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::CHANGED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 412, self::refused('changedSinceRead', 'Someone changed this event since you opened it. Open it again, then save.'));

        $this->post('/admin/events', self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods']]))->assertRedirect('http://localhost/admin/events/'.self::EVENT)
            ->assertSessionHas('admin.kept.eventTaxClassesNotSaved', ['words' => 'The event was created. Its tax classes were not saved: Someone changed this event since you opened it. Open it again, then save. Set them on its page.']);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass'));
        $fee = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass');
        $this->assertCount(1, $fee);
        $this->assertSame(self::CREATED_TAG, $fee[0]['headers']['If-Match'], 'The first line sent takes the creation\'s tag, never the read\'s.');
    }

    public function test_a_create_with_no_line_chosen_apart_reads_nothing_more(): void
    {
        $this->managing();
        $this->api->respond('POST', '/api/v1/events', 201, self::created());

        $this->post('/admin/events', self::newForm())->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/events'], $this->changes());
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT));
    }
}
