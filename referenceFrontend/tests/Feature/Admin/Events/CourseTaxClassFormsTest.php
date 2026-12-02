<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\PricingLevelAnswers as Levels;

/**
 * The tax class of the seat and of the materials fee of every class of a course, on the form that changes
 * the course (docs/design.md PAY-67, setCourseTaxClass), as a general event's form asks its own: drawn only
 * while a class of the tax table is taxed, disabled for a person who may not set it, chosen as the course
 * has it, set before the other changes only where the class chosen is not the one drawn, with the tag the
 * form was drawn with and the advice, and refused beside its field in the server's words. A class's form
 * draws its course's classes read only.
 */
final class CourseTaxClassFormsTest extends EventsScreenTestCase
{
    /** The header the modal's script sends. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    /** The course's tag as the change form reads it. */
    private const string READ_TAG = '"r2d6b0c1e9f8a7b6c5d4e3f2a1b0c9d8e"';

    /** The second pricing level's id. */
    private const string SECOND_LEVEL = 'LevelLevelLevelLevel02';

    /** The course's tag as the write of its seat's class answers it. */
    private const string CHANGED_TAG = '"r9e8d7c6b5a4f3e2d1c0b9a8f7e6d5c4b"';

    /** The course's tag as the write of its materials fee's class answers it. */
    private const string READ_AGAIN_TAG = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The course's tag as createCourse answers it. */
    private const string CREATED_TAG = '"r1a2b3c4d5e6f708192a3b4c5d6e7f809"';

    /** The idempotency key the form that makes a course carries. */
    private const string KEY = 'fedcba9876543210fedcba9876543210';

    /** The values the change form of the course below is drawn with. */
    private const array DRAWN = ['name' => 'Sample course', 'description' => '', 'memberPrice' => '20.00', 'nonmemberPrice' => '35.00', 'materialsFee' => '', 'lengthMinutes' => '120', 'seats' => '6',
        'categoryIds' => '', 'taxClasses' => ['classSeat' => '', 'materialsFee' => 'supplies']];

    /**
     * The course whose materials fee is set apart in Supplies, as readCourse answers it to a reader of the tax table.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function taxedCourse(array $fields = []): array
    {
        return [...self::course(self::COURSE, 'Sample course'), 'etag' => self::READ_TAG, 'taxClasses' => [['lineType' => 'materialsFee', 'taxClassKey' => 'supplies']], ...$fields];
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
     * The change form as the browser sends it, drawn from the course.
     *
     * @param  array<string, mixed>  $typed  Fields typed over the values drawn.
     * @return array<string, mixed>
     */
    private static function changeForm(array $typed = []): array
    {
        return [...self::DRAWN, 'categoryIds' => [], 'currency' => 'USD', 'drawn' => self::DRAWN, 'etag' => self::READ_TAG, ...$typed];
    }

    /**
     * The form that makes a course as the browser sends it.
     *
     * @param  array<string, mixed>  $typed  Fields typed over the defaults.
     * @return array<string, mixed>
     */
    private static function newForm(array $typed = []): array
    {
        return ['idempotencyKey' => self::KEY, 'name' => 'Sample course', 'currency' => 'USD', 'taxClasses' => ['classSeat' => '', 'materialsFee' => ''], 'advisedBy' => '', ...$typed];
    }

    /**
     * The new course as createCourse answers it, with its own tag and no line set apart.
     *
     * @return array<string, mixed>
     */
    private static function created(): array
    {
        return self::taxedCourse(['etag' => self::CREATED_TAG, 'taxClasses' => []]);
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
     * Sign in an admin who reads and manages courses and reads the tax table, with the tax table's permission given.
     *
     * @param  PermissionKey  $tax  What they may do with the tax table.
     */
    private function managing(PermissionKey $tax = PermissionKey::MoneyTaxClassEdit): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, $tax, PermissionKey::MoneyTaxTableView);
        $this->scriptChoices();
    }

    /**
     * The course's change form, as the modal asks it.
     *
     * @return string Its markup.
     */
    private function editForm(): string
    {
        return (string) $this->get('/admin/courses/'.self::COURSE)->assertOk()->getContent();
    }

    public function test_the_fields_are_drawn_after_the_materials_fee_with_a_taxed_class_and_chosen_as_the_course_has_them(): void
    {
        $this->managing();
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $html = $this->editForm();

        $this->assertMatchesRegularExpression('/Materials fee.*Tax class of the seat.*As class seats.*Goods \(not taxed\).*Supplies.*Tax class of the materials fee.*As materials fees.*Advised by.*For every class of this course\..*Duration of a meeting/s', $html);
        $this->assertMatchesRegularExpression('/name="taxClasses\[classSeat\]"[^>]*>\s*<option value="" selected>As class seats/', $html);
        $this->assertMatchesRegularExpression('/name="taxClasses\[materialsFee\]".*?<option value="supplies" selected>Supplies</s', $html);
        $this->assertStringContainsString('name="drawn[taxClasses][materialsFee]" value="supplies"', $html);
        $this->assertStringContainsString('name="etag" value="'.e(self::READ_TAG).'"', $html, 'The form carries the course\'s tag as it was read.');
        $this->assertDoesNotMatchRegularExpression('/<select [^>]*name="taxClasses\[classSeat\]"[^>]*disabled/', $html);
    }

    public function test_while_no_class_is_taxed_neither_the_change_form_nor_the_form_that_makes_a_course_draws_a_tax_field(): void
    {
        $this->managing();
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table(false));

        $html = $this->editForm();
        $new = (string) $this->get('/admin/courses/new', self::FROM_MODAL)->assertOk()->getContent();

        $this->assertStringContainsString('Materials fee', $html);
        $this->assertStringNotContainsString('Tax class of the seat', $html);
        $this->assertStringNotContainsString('name="advisedBy"', $html);
        $this->assertStringNotContainsString('Tax class of the seat', $new);
        $this->assertStringNotContainsString('name="advisedBy"', $new);
    }

    public function test_a_person_who_may_not_set_the_classes_is_drawn_them_disabled_with_the_kits_words(): void
    {
        $this->managing(PermissionKey::MoneyTaxTableView);
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $html = $this->editForm();

        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\[classSeat\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<select [^>]*name="taxClasses\[materialsFee\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*disabled/', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);
    }

    public function test_a_course_with_several_levels_sets_a_line_changed_with_its_level(): void
    {
        $this->managing();
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));
        $levels = static fn (string $vipFee): array => ['levels' => ['LevelLevelLevelLevel01' => ['classSeat' => '', 'materialsFee' => ''], 'LevelLevelLevelLevel02' => ['classSeat' => '', 'materialsFee' => $vipFee]]];
        $drawn = [...self::DRAWN, 'taxClasses' => $levels('')];

        $this->patch('/admin/courses/'.self::COURSE, [...$drawn, 'categoryIds' => [], 'currency' => 'USD', 'drawn' => $drawn, 'etag' => self::READ_TAG, 'taxClasses' => $levels('supplies'), 'advisedBy' => 'The accountant'])
            ->assertSessionHas('admin.done', 'The course was changed.');

        $calls = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass');
        $this->assertCount(1, $calls);
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant', 'pricingLevelId' => 'LevelLevelLevelLevel02'], $calls[0]['body']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass'));
    }

    public function test_a_save_that_changes_one_line_sets_that_one_first_with_the_tag_the_form_was_drawn_with_and_the_advice(): void
    {
        $this->managing();
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));
        $this->api->answer('PATCH', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());

        $this->patch('/admin/courses/'.self::COURSE, self::changeForm(['name' => 'Typed again', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant']))
            ->assertRedirect('http://localhost/admin/courses/'.self::COURSE)->assertSessionHas('admin.done', 'The course was changed.');

        $calls = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass');
        $this->assertCount(1, $calls);
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant'], $calls[0]['body']);
        $this->assertSame(self::READ_TAG, $calls[0]['headers']['If-Match']);
        $this->assertSame(self::CHANGED_TAG, $this->api->callsTo('PATCH', '/api/v1/courses/'.self::COURSE)[0]['headers']['If-Match'] ?? null, 'The fields go with the tag the class\'s write answered.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE), 'Nothing is read again for a tag.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_second_line_goes_with_the_tag_the_first_answered(): void
    {
        $this->managing();
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 200, self::taxedCourse(['etag' => self::READ_AGAIN_TAG]));

        $this->patch('/admin/courses/'.self::COURSE, self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => '']]))
            ->assertSessionHas('admin.done', 'The course was changed.');

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/courses/'.self::COURSE));
        $fee = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass');
        $this->assertSame(self::READ_TAG, $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass')[0]['headers']['If-Match']);
        $this->assertSame(['taxClassKey' => null], $fee[0]['body']);
        $this->assertSame(self::CHANGED_TAG, $fee[0]['headers']['If-Match']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE), 'Nothing is read again for a tag.');
    }

    public function test_a_save_that_changes_no_class_sends_none(): void
    {
        $this->managing();
        $this->api->answer('PATCH', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());

        $this->patch('/admin/courses/'.self::COURSE, self::changeForm(['name' => 'Typed again', 'advisedBy' => 'The accountant']))->assertSessionHas('admin.done', 'The course was changed.');
        $this->patch('/admin/courses/'.self::COURSE, self::changeForm())->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_class_alone_sent_by_a_person_who_may_set_classes_and_not_manage_the_course_is_answered_as_its_disabled_select(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);

        $this->patch('/admin/courses/'.self::COURSE, self::changeForm(['taxClasses' => ['classSeat' => 'goods', 'materialsFee' => '']]))
            ->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'The class, drawn disabled with the course\'s own fields, is not sent, and not left out without a word.');
    }

    public function test_a_refused_class_is_drawn_beside_its_field_with_what_was_typed(): void
    {
        $this->managing();
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 400,
            self::refused('malformed', 'Say who advised a taxed class.', ['taxClassKey' => 'Supplies is taxed: say who advised it.']));

        $this->patch('/admin/courses/'.self::COURSE, self::changeForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies']]))->assertRedirect('/admin/courses/'.self::COURSE);

        $html = (string) $this->get('/admin/courses/'.self::COURSE)->assertSee('Say who advised a taxed class.')->assertSee('Supplies is taxed: say who advised it.')->getContent();
        $this->assertMatchesRegularExpression('/<select class="[^"]*is-invalid[^"]*" id="course-taxClasses-classSeat".*?<option value="supplies" selected>Supplies</s', $html, 'The refusal is beside the seat\'s field, with the class chosen put back.');
        $this->assertDoesNotMatchRegularExpression('/is-invalid[^"]*" id="course-taxClasses-materialsFee"/', $html);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/courses/'.self::COURSE), 'Nothing else is saved.');
    }

    public function test_a_classs_form_draws_its_courses_classes_read_only(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<dt class="col-7">Tax class of the seat</dt><dd class="col-5" data-testid="classTaxClass-classSeat">As class seats</dd>#', $html);
        $this->assertMatchesRegularExpression('#<dt class="col-7">Tax class of the materials fee</dt><dd class="col-5" data-testid="classTaxClass-materialsFee">Supplies</dd>#', $html);
        $this->assertStringNotContainsString('name="taxClasses', $html, 'Nothing is set on a class.');
        $this->assertStringContainsString('Open the course', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/taxTable'), 'The table is read once, for the name of the class set apart.');
    }

    public function test_a_classs_form_reads_the_table_in_the_round_after_its_course_and_the_rest_with_the_course(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse());
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame(
            [['readOrganization', 'readEvent'], ['readCourse', 'listEventCategories', 'listCourses', 'listEventAreas', 'listEventPublishers', 'listEventCheckInTablets'], ['readTaxTable']],
            $this->api->sentTogether,
            'Once the event is read, what needs only the event goes together, and the table its course names a class from after the course.',
        );
    }

    public function test_a_classs_form_whose_course_sets_nothing_apart_reads_no_table(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse(['taxClasses' => []]));

        $plain = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="classTaxClass-materialsFee">As materials fees</dd>', $plain);
        $this->assertStringContainsString('data-testid="classTaxClass-classSeat">As class seats</dd>', $plain);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/taxTable'), 'A course that sets nothing apart reads no table.');
    }

    public function test_a_viewers_form_refused_on_another_field_still_shows_the_courses_own_classes(): void
    {
        $this->managing(PermissionKey::MoneyTaxTableView);
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse(['taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'goods'], ['lineType' => 'materialsFee', 'taxClassKey' => 'supplies']]]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());
        $this->api->answer('PATCH', '/api/v1/courses/'.self::COURSE, 400, self::refused('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the course a name.']));
        $form = self::changeForm(['name' => 'Typed again', 'drawn' => [...self::DRAWN, 'taxClasses' => ['classSeat' => 'goods', 'materialsFee' => 'supplies']]]);
        unset($form['taxClasses']);

        $this->patch('/admin/courses/'.self::COURSE, $form)->assertRedirect('/admin/courses/'.self::COURSE);

        $html = (string) $this->get('/admin/courses/'.self::COURSE)->assertSee('Give the course a name.')->getContent();
        $this->assertMatchesRegularExpression('/name="taxClasses\[classSeat\]"[^>]*disabled.*?<option value="goods" selected>Goods/s', $html);
        $this->assertMatchesRegularExpression('/name="taxClasses\[materialsFee\]"[^>]*disabled.*?<option value="supplies" selected>Supplies</s', $html);
    }

    public function test_the_new_form_draws_the_fields_at_the_classes_of_their_types_where_a_class_is_taxed(): void
    {
        $this->managing();
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/courses/new', self::FROM_MODAL)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/Materials fee.*Tax class of the seat.*As class seats.*Supplies.*Tax class of the materials fee.*As materials fees.*Advised by.*For every class of this course\..*Duration of a meeting/s', $html);
        $this->assertMatchesRegularExpression('/name="pricingLevels\[0\]\[taxClasses\]\[classSeat\]"[^>]*>\s*<option value="" selected>As class seats/', $html);
        $this->assertMatchesRegularExpression('/name="pricingLevels\[0\]\[taxClasses\]\[materialsFee\]"[^>]*>\s*<option value="" selected>As materials fees/', $html);
        $this->assertStringNotContainsString('name="drawn[taxClasses]', $html, 'A course not made yet has nothing drawn to compare with.');
        $this->assertDoesNotMatchRegularExpression('/<select [^>]*name="pricingLevels\[0\]\[taxClasses\]\[classSeat\]"[^>]*disabled/', $html);
    }

    public function test_the_new_form_draws_the_fields_disabled_with_the_kits_words_for_a_person_who_may_not_set_them(): void
    {
        $this->managing(PermissionKey::MoneyTaxTableView);
        $this->api->answer('GET', '/api/v1/taxTable', 200, self::table());

        $html = (string) $this->get('/admin/courses/new', self::FROM_MODAL)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select [^>]*name="pricingLevels\[0\]\[taxClasses\]\[classSeat\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<select [^>]*name="pricingLevels\[0\]\[taxClasses\]\[materialsFee\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<input [^>]*name="advisedBy"[^>]*disabled/', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);
    }

    public function test_create_sets_each_line_chosen_apart_seat_first_with_the_creations_tag_and_the_advice_before_the_picture(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::created());
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 200, self::taxedCourse(['etag' => self::READ_AGAIN_TAG]));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/picture', 200, self::taxedCourse(['etag' => self::READ_AGAIN_TAG]));

        $this->post('/admin/courses', self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods'], 'advisedBy' => 'The accountant',
            'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\nsample")]))
            ->assertRedirect('http://localhost/admin/courses/'.self::COURSE)->assertSessionHas('admin.done', 'The course was created.');

        $this->assertSame(['POST /api/v1/courses', 'PUT /api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 'PUT /api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass',
            'PUT /api/v1/courses/'.self::COURSE.'/picture'], $this->changes());
        $seat = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass')[0];
        $fee = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass')[0];
        $this->assertSame(['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant'], $seat['body']);
        $this->assertSame(self::CREATED_TAG, $seat['headers']['If-Match'], 'The first line goes with the tag the creation answered.');
        $this->assertSame(['taxClassKey' => 'goods', 'advisedBy' => 'The accountant'], $fee['body']);
        $this->assertSame(self::CHANGED_TAG, $fee['headers']['If-Match'], 'The second goes with the tag the first answered.');
        $this->assertSame(self::READ_AGAIN_TAG, $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/picture')[0]['headers']['If-Match'] ?? null, 'The picture goes with the tag the last line answered.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE), 'The course is read once, to compare its lines, and never again for a tag.');
    }

    public function test_create_with_several_levels_sets_each_levels_lines_as_its_row_chose_them(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"rec5c40ba3de85f1fc388bc38de08a797"', ...self::created(), 'pricingLevels' => [Levels::level(Levels::ID, 'Regular', null), Levels::level(self::SECOND_LEVEL, 'VIP', null)]]);
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));

        $this->post('/admin/courses', self::newForm(['taxClasses' => [], 'pricingLevels' => [['name' => 'Regular', 'memberPrice' => '10', 'taxClasses' => ['classSeat' => '', 'materialsFee' => '']], ['name' => 'VIP', 'memberPrice' => '20', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods']]], 'advisedBy' => 'The accountant']))
            ->assertSessionHas('admin.done', 'The course was created.');

        $seat = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass');
        $fee = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass');
        $this->assertSame([['taxClassKey' => 'supplies', 'advisedBy' => 'The accountant', 'pricingLevelId' => self::SECOND_LEVEL]], array_column($seat, 'body'), 'The second row\'s seat is set on the second level alone.');
        $this->assertSame([['taxClassKey' => 'goods', 'advisedBy' => 'The accountant', 'pricingLevelId' => self::SECOND_LEVEL]], array_column($fee, 'body'));
    }

    public function test_create_with_one_level_sets_the_lines_its_row_chose_for_the_course(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::created());
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));

        $this->post('/admin/courses', self::newForm(['taxClasses' => [], 'pricingLevels' => [['memberPrice' => '10', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => '']]]]))
            ->assertSessionHas('admin.done', 'The course was created.');

        $this->assertSame([['taxClassKey' => 'supplies']], array_column($this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass'), 'body'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_create_sets_no_line_left_at_the_class_of_its_type(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::created());
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG]));

        $this->post('/admin/courses', self::newForm(['taxClasses' => ['classSeat' => '', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant']))
            ->assertSessionHas('admin.done', 'The course was created.');

        $this->assertSame(['POST /api/v1/courses', 'PUT /api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass'], $this->changes());
        $this->assertSame(self::CREATED_TAG, $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass')[0]['headers']['If-Match']);
    }

    public function test_classes_chosen_anyway_by_a_person_who_may_not_set_them_make_no_course_and_say_so_in_the_kits_words(): void
    {
        $this->managing(PermissionKey::MoneyTaxTableView);

        $this->post('/admin/courses', self::newForm(['pricingLevels' => [['memberPrice' => '10', 'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => '']]]]))->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'Nothing is sent: the course is not made without the classes chosen.');
    }

    public function test_a_class_refused_after_the_course_is_made_goes_on_to_the_course_with_a_notice_that_stays_and_still_sends_the_picture(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 400, self::refused('malformed', 'Say who advised a taxed class.', ['taxClassKey' => 'Supplies is taxed: say who advised it.']));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/picture', 200, self::created());
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE, 200, self::created());
        $this->api->fallback('GET', '/api/v1/taxTable', 200, self::table());

        $this->post('/admin/courses', self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'],
            'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\nsample")]))
            ->assertRedirect('http://localhost/admin/courses/'.self::COURSE)->assertSessionMissing('admin.done');

        $this->assertSame(['POST /api/v1/courses', 'PUT /api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 'PUT /api/v1/courses/'.self::COURSE.'/picture'], $this->changes(),
            'The course stands, no later line is set, and the picture is still sent.');
        $this->assertSame(self::CREATED_TAG, $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/picture')[0]['headers']['If-Match'] ?? null, 'No line was set, so the picture goes with the tag the creation answered.');
        $this->get('/admin/courses/'.self::COURSE)->assertOk()
            ->assertSee('data-testid="taxClassesNotSaved">The course was created. Its tax classes were not saved: Say who advised a taxed class. Set them on this page.</div>', false);
    }

    public function test_a_second_press_of_create_sends_the_same_key_and_sets_no_line_the_first_press_set(): void
    {
        $this->managing();
        $this->api->fallback('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::created());
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass', 200, self::taxedCourse(['etag' => self::CHANGED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 200, self::taxedCourse(['etag' => self::READ_AGAIN_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies'], ['lineType' => 'materialsFee', 'taxClassKey' => 'goods']]]));
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse(['etag' => self::READ_AGAIN_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies'], ['lineType' => 'materialsFee', 'taxClassKey' => 'goods']]]));
        $form = self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods']]);

        $this->post('/admin/courses', $form)->assertRedirect('http://localhost/admin/courses/'.self::COURSE);
        $this->post('/admin/courses', $form)->assertRedirect('http://localhost/admin/courses/'.self::COURSE)->assertSessionHas('admin.done', 'The course was created.')->assertSessionMissing('admin.kept.courseTaxClassesNotSaved');

        $made = $this->api->callsTo('POST', '/api/v1/courses');
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $made), 'Both presses carry the form\'s one key, which the server answers once.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass'), 'The second press sets no line the first set.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass'));
    }

    public function test_a_second_press_after_a_first_that_set_the_seat_alone_sends_the_fee_alone_with_the_creations_tag_and_says_where_it_is_refused(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, self::taxedCourse(['etag' => self::CHANGED_TAG, 'taxClasses' => [['lineType' => 'classSeat', 'taxClassKey' => 'supplies']]]));
        $this->api->answer('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass', 412, self::refused('changedSinceRead', 'Someone changed this course since you opened it. Open it again, then save.'));

        $this->post('/admin/courses', self::newForm(['taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'goods']]))->assertRedirect('http://localhost/admin/courses/'.self::COURSE)
            ->assertSessionHas('admin.kept.courseTaxClassesNotSaved', ['words' => 'The course was created. Its tax classes were not saved: Someone changed this course since you opened it. Open it again, then save. Set them on this page.']);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/classSeat/taxClass'));
        $fee = $this->api->callsTo('PUT', '/api/v1/courses/'.self::COURSE.'/lineTypes/materialsFee/taxClass');
        $this->assertCount(1, $fee);
        $this->assertSame(self::CREATED_TAG, $fee[0]['headers']['If-Match'], 'The first line sent takes the creation\'s tag, never the read\'s.');
    }

    public function test_a_create_with_no_line_chosen_apart_reads_nothing_more(): void
    {
        $this->managing();
        $this->api->answer('POST', '/api/v1/courses', 201, self::created());

        $this->post('/admin/courses', self::newForm())->assertSessionHas('admin.done', 'The course was created.');

        $this->assertSame(['POST /api/v1/courses'], $this->changes());
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }
}
