<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\InstructorPay\PayArrangementInput;
use App\Http\Controllers\Admin\InstructorPay\PayArrangementWords;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * How the instructors of a course and of a class are paid (docs/design.md INS-3), with the client faked:
 * the Instructor pay card of each page, drawn only where the answer carries the arrangement and, on an
 * event, only for a class, its line for each type, From the course, each instructor's percent and Equal
 * parts, and no press of its own, the old forms gone; Edit enabled for a person who may set the pay alone;
 * the group Instructor pay of a course's Edit and of a class's Edit, drawn from the arrangement in force,
 * disabled and never sent without the permission to set it, sent only where it changed, last after the
 * record's own calls and with the tag the call before answered; From the course, which clears a class's own;
 * a course reading no From the course; a field that cannot be read, which sends nothing; a refusal of the pay,
 * or of the picture before it, which keeps what was typed; the pay sent only for a class as read that stays one;
 * the group for This event alone of a run; none once a class is canceled or its attendance submitted with pay
 * set; and, where none was set then, the group to set it once.
 */
final class InstructorPayScreensTest extends EventsScreenTestCase
{
    /** The course's tag as {@see scriptCourse()} answers it. */
    private const string COURSE_TAG = '"r306f8439460303a487f163b5fece79bb"';

    /** A record's tag as the first call of a save answers it. */
    private const string TAG_ONE = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** A record's tag as the second call of a save answers it. */
    private const string TAG_TWO = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The course's path on the API. */
    private const string COURSE_PATH = '/api/v1/courses/'.self::COURSE;

    /** The class's path on the API. */
    private const string EVENT_PATH = '/api/v1/events/'.self::EVENT;

    /** The course's page. */
    private const string COURSE_PAGE = 'http://localhost/admin/courses/'.self::COURSE;

    /** The class's page. */
    private const string EVENT_PAGE = 'http://localhost/admin/events/'.self::EVENT;

    /**
     * An arrangement as the API answers it on a course: every field null but those given.
     *
     * @param  array<string, mixed>  $fields  The type and what it needs.
     * @return array<string, mixed>
     */
    private static function arrangement(array $fields = []): array
    {
        return ['type' => null, 'amount' => null, 'per' => null, 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null, ...$fields];
    }

    /**
     * An arrangement as the API answers it on a class, of its own unless told otherwise.
     *
     * @param  array<string, mixed>  $fields  The type, what it needs, and the class's own fields.
     * @return array<string, mixed>
     */
    private static function eventArrangement(array $fields = []): array
    {
        return [...self::arrangement(), 'fromCourse' => false, 'shares' => [], 'sharesEqual' => true, ...$fields];
    }

    /**
     * A flat fee of fifty dollars for the class.
     *
     * @return array<string, mixed>
     */
    private static function flat(): array
    {
        return ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'class'];
    }

    /**
     * An instructor's share.
     *
     * @param  string  $word  The word their id is made from.
     * @param  string  $name  Their name.
     * @param  int  $percent  Their percent.
     * @return array{personId: string, name: string, percent: int}
     */
    private static function share(string $word, string $name, int $percent): array
    {
        return ['personId' => A::id($word), 'name' => $name, 'percent' => $percent];
    }

    /**
     * The class as readEvent answers it with this arrangement, or none given.
     *
     * @param  ?array<string, mixed>  $arrangement  The arrangement; null where the answer leaves it out.
     * @param  array<string, mixed>  $managed  Fields of the managed answer.
     * @param  array<string, mixed>  $event  Fields of its calendar part.
     * @return array<string, mixed>
     */
    private static function classWith(?array $arrangement, array $managed = [], array $event = []): array
    {
        return self::managed([...$managed, ...($arrangement === null ? [] : ['payArrangement' => $arrangement])], $event);
    }

    /**
     * Script one read of the class with this arrangement, or none given.
     *
     * @param  ?array<string, mixed>  $arrangement  The arrangement; null where the answer leaves it out.
     * @param  array<string, mixed>  $managed  Fields of the managed answer.
     * @param  array<string, mixed>  $event  Fields of its calendar part.
     */
    private function scriptEvent(?array $arrangement, array $managed = [], array $event = []): void
    {
        $this->api->answer('GET', self::EVENT_PATH, 200, self::classWith($arrangement, $managed, $event));
    }

    /**
     * The fields of a class canceled an hour ago, whose pay can no longer be set, so its page says it in words.
     *
     * @return array{cancellation: array{canceledAt: string, reason: string}}
     */
    private static function canceled(): array
    {
        return ['cancellation' => ['canceledAt' => self::at('-1 hour'), 'reason' => 'The room flooded.']];
    }

    /**
     * The course as readCourse answers it with this arrangement, or none given.
     *
     * @param  ?array<string, mixed>  $arrangement  The arrangement; null where the answer leaves it out.
     * @param  array<string, mixed>  $fields  Its other fields over the defaults.
     * @return array<string, mixed>
     */
    private static function courseWith(?array $arrangement, array $fields = []): array
    {
        return [...self::course(self::COURSE, 'Sample course'), 'etag' => self::COURSE_TAG, ...($arrangement === null ? [] : ['payArrangement' => $arrangement]), ...$fields];
    }

    /**
     * Script one read of the course with this arrangement, or none given.
     *
     * @param  ?array<string, mixed>  $arrangement  The arrangement; null where the answer leaves it out.
     */
    private function scriptCourse(?array $arrangement): void
    {
        $this->api->answer('GET', self::COURSE_PATH, 200, self::courseWith($arrangement));
    }

    /**
     * Script what a course's Edit and a class's Edit read beside the record: the categories, the courses, the
     * areas, and the documents a course may carry.
     */
    private function scriptForms(): void
    {
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
    }

    public function test_the_cards_draw_the_pay_with_no_press_and_the_old_forms_are_gone(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptCourse(self::arrangement(self::flat()));
        $this->scriptCourse(null);
        $this->scriptEvent(self::eventArrangement(self::flat()));

        $course = $this->get('/admin/courses/'.self::COURSE);
        $none = $this->get('/admin/courses/'.self::COURSE)->assertOk();
        $class = $this->get('/admin/events/'.self::EVENT)->assertOk();

        self::assertAdminPage($course);
        $course->assertSeeInOrder(['Instructor pay', 'name="pay[type]" value="flat" required checked', 'name="pay[flatAmount]" value="50.00"'], false);
        $none->assertSee('Sample course')->assertDontSee('data-testid="instructorPayGroup"', false)->assertSee('data-testid="payHidden">'.NoPermission::WORDS, false);
        $class->assertSeeInOrder(['id="eventPaySection"', 'data-testid="instructorPayGroup"', 'name="pay[flatAmount]" value="50.00"'], false)->assertDontSee('data-testid="payLine"', false);
        foreach ([$course, $class] as $page) {
            $page->assertDontSee('/payArrangement', false)->assertDontSee('data-testid="editInstructorPay"', false)->assertDontSee('data-testid="useCoursePay"', false);
        }
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->call($method, self::COURSE_PAGE.'/payArrangement', ['etag' => self::COURSE_TAG, 'pay' => ['type' => 'none']])->assertStatus($method === 'GET' ? 404 : 405);
            $this->call($method, self::EVENT_PAGE.'/payArrangement', ['etag' => self::EVENT_TAG, 'pay' => ['type' => 'none']])->assertStatus($method === 'GET' ? 404 : 405);
        }
        $this->assertSame([], $this->changes(), 'Nothing answers at the old addresses.');
    }

    public function test_a_class_whose_pay_can_no_longer_be_set_says_each_type_in_one_line_and_not_set(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView);
        $lines = [
            'Not set' => [],
            'None' => ['type' => 'none'],
            'Flat fee: $50.00 for the class' => self::flat(),
            'Flat fee: $50.00 for each meeting' => [...self::flat(), 'per' => 'meeting'],
            'Hourly: $25.00 an hour, for the hours scheduled' => ['type' => 'hourly', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'hours' => 'scheduled'],
            'Hourly: $25.00 an hour, for the hours taught' => ['type' => 'hourly', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'hours' => 'taught'],
            'Per attendee: $5.00 for each person who attends' => ['type' => 'perAttendee', 'amount' => ['amount' => 500, 'currency' => 'USD']],
            'Percent of fees: 60%' => ['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => false],
            'Percent of fees: 60%, materials fee included' => ['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => true],
        ];
        foreach ($lines as $fields) {
            $this->scriptEvent(self::eventArrangement($fields), ['state' => 'canceled'], self::canceled());
        }

        foreach (array_keys($lines) as $line) {
            $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('data-testid="payLine">'.e($line).'</p>', false);
        }
    }

    public function test_no_card_is_drawn_where_the_answer_leaves_the_arrangement_out_or_for_an_event_that_is_no_class(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptEvent(null);
        $this->scriptEvent(self::eventArrangement(self::flat()), [], ['type' => 'generalEvent', 'course' => null, 'title' => 'A general one']);

        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('Safety class one')->assertDontSee('data-testid="instructorPay"', false);
        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('A general one')->assertDontSee('data-testid="instructorPay"', false);
    }

    public function test_a_class_following_its_course_says_so_and_several_instructors_show_their_percents_and_equal_parts(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView);
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'fromCourse' => true, 'sharesEqual' => true, 'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]), ['state' => 'canceled'], self::canceled());
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'sharesEqual' => false, 'shares' => [self::share('ann', 'Ann Teacher', 70), self::share('bo', 'Bo Teacher', 30)]]), ['state' => 'canceled'], self::canceled());
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'shares' => [self::share('ann', 'Ann Teacher', 100)]]), ['state' => 'canceled'], self::canceled());

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Instructor pay', 'Flat fee: $50.00 for the class', 'From the course.', 'Ann Teacher: 50%', 'Bo Teacher: 50%', 'Equal parts']);

        $own = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $own->assertSeeInOrder(['Ann Teacher: 70%', 'Bo Teacher: 30%'])->assertDontSee('From the course.')->assertDontSee('Equal parts');

        $one = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $one->assertSee('data-testid="payLine"', false)->assertDontSee('data-testid="payShares"', false)->assertDontSee('Equal parts');
    }

    public function test_the_courses_save_and_the_classs_save_are_offered_to_a_person_who_may_set_the_pay_alone(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptCourse(self::arrangement(self::flat()));
        $this->scriptEvent(self::eventArrangement(self::flat()));
        $this->scriptEvent(self::eventArrangement(self::flat()), [], ['attendanceSubmittedAt' => self::at('-1 hour')]);

        $this->get('/admin/courses/'.self::COURSE)->assertOk()->assertSee('data-mh-record-save data-testid="save">Save</button>', false);
        $open = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<button[^>]*data-mh-record-save[^>]*data-testid="save"#', $open, 'Save can be pressed, for the pay alone.');
        $this->assertFalse(self::element($open, 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'));
        $this->assertTrue(self::element($open, 'fieldset[data-testid="eventOwnFields"]')->hasAttribute('disabled'));
        self::assertControlDisabled($this->get('/admin/events/'.self::EVENT)->assertOk(), 'save');
    }

    public function test_the_course_page_draws_save_disabled_for_a_person_who_may_read_the_pay_and_change_nothing(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView);
        $this->scriptCourse(self::arrangement(self::flat()));

        self::assertControlDisabled($this->get('/admin/courses/'.self::COURSE)->assertOk(), 'save');
    }

    public function test_the_courses_edit_draws_the_group_after_its_picture_from_the_arrangement(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->scriptCourse(self::arrangement(['type' => 'hourly', 'amount' => ['amount' => 2550, 'currency' => 'USD'], 'hours' => 'taught']));
        $this->scriptCourse(self::arrangement());

        $form = $this->get(self::COURSE_PAGE);
        $unset = (string) $this->get(self::COURSE_PAGE)->assertOk()->getContent();

        self::assertAdminPage($form);
        $html = (string) $form->getContent();
        $group = self::element($html, 'fieldset[data-testid="instructorPayGroup"]');
        $this->assertFalse($group->hasAttribute('disabled'));
        $this->assertFalse(self::element($html, 'fieldset[data-testid="courseOwnFields"]')->hasAttribute('disabled'));
        $this->assertLessThan(strpos($html, 'data-testid="instructorPayGroup"'), strpos($html, 'name="picture"'), 'The pay stands after the picture.');
        $form->assertSeeInOrder(['<legend class="form-label">Instructor pay</legend>', 'Type', 'Flat fee', 'Hourly', 'Per attendee', 'Percent of fees', 'None', 'Amount', 'Paid for',
            'Amount an hour', 'Hours', 'Instructors press Start class, and submitting attendance ends it.', 'Amount for each person', 'Percent', 'Count the materials fee'], false);
        $form->assertSee('name="pay[type]" value="hourly" required checked', false)->assertSee('name="pay[hourlyAmount]" value="25.50"', false)
            ->assertSee('data-mh-shown-when="pay[type]:hourly"', false)->assertSee('name="pay[currency]" value="USD"', false);
        $this->assertStringNotContainsString('pay[fromCourse]', $html, 'A course follows nothing.');
        $this->assertStringNotContainsString('Percent for each instructor', $html);
        $this->assertStringContainsString('name="pay[type]" value="flat" required checked', $unset, 'A course with nothing set opens on a flat fee.');
    }

    public function test_without_the_permission_to_set_the_pay_the_group_is_drawn_disabled_and_never_sent(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView);
        $this->scriptForms();
        $this->scriptCourse(self::arrangement(self::flat()));
        $this->api->answer('PATCH', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));

        $html = (string) $this->get(self::COURSE_PAGE)->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="instructorPayNoPermission">'.NoPermission::WORDS.'</div>', $html);
        $form = self::fieldsOf($html, 'courseForm');
        $this->assertArrayNotHasKey('pay', $form, 'Nothing of it is sent.');

        $this->patch(self::COURSE_PAGE, [...$form, 'name' => 'Sample course two', 'pay' => ['drawn' => 'flat|50.00|class', 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '75', 'per' => 'class']])
            ->assertRedirect(self::COURSE_PAGE)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'A group sent anyway is answered as the disabled group, and nothing of the save is sent.');
    }

    public function test_the_courses_save_sends_the_pay_only_where_it_changed_last_with_the_tag_the_call_before_answered(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');

        $this->patch(self::COURSE_PAGE, $form)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch(self::COURSE_PAGE, [...$form, 'pay' => [...$form['pay'], 'hourlyAmount' => '30', 'perAttendeeAmount' => '4']])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->assertSame([], $this->changes(), 'A group left as drawn sends nothing, nor a field of a type not chosen.');

        $this->api->answer('PATCH', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat()), ['etag' => self::TAG_ONE]));
        $this->api->answer('PUT', self::COURSE_PATH.'/picture', 200, self::courseWith(self::arrangement(self::flat()), ['etag' => self::TAG_TWO]));
        $this->api->answer('PUT', self::COURSE_PATH.'/payArrangement', 200, self::arrangement(['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => true]));

        $this->patch(self::COURSE_PAGE, [...$form, 'name' => 'Sample course two', 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture"),
            'pay' => [...$form['pay'], 'type' => 'feePercent', 'percent' => '60', 'materialsFeeCounts' => '1']])
            ->assertRedirect(self::COURSE_PAGE)->assertSessionHas('admin.done', 'The course was changed.');

        $this->assertSame(['PATCH '.self::COURSE_PATH, 'PUT '.self::COURSE_PATH.'/picture', 'PUT '.self::COURSE_PATH.'/payArrangement'], $this->changes());
        $this->assertSame([self::COURSE_TAG, self::TAG_ONE, self::TAG_TWO], $this->tags(), 'Each call goes with the tag the one before answered.');
        $this->assertSame(['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => true], $this->api->callsTo('PUT', self::COURSE_PATH.'/payArrangement')[0]['body'] ?? null);
    }

    public function test_the_courses_pay_sends_the_chosen_types_fields_alone_exactly_as_typed(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement()));
        $this->api->fallback('PUT', self::COURSE_PATH.'/payArrangement', 200, self::arrangement());
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');
        $every = ['flatAmount' => '50', 'per' => 'meeting', 'hourlyAmount' => '25.50', 'hours' => 'taught', 'perAttendeeAmount' => '5', 'percent' => '60', 'materialsFeeCounts' => '1'];
        $sent = [
            'flat' => ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'meeting'],
            'hourly' => ['type' => 'hourly', 'amount' => ['amount' => 2550, 'currency' => 'USD'], 'hours' => 'taught'],
            'perAttendee' => ['type' => 'perAttendee', 'amount' => ['amount' => 500, 'currency' => 'USD']],
            'feePercent' => ['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => true],
            'none' => ['type' => 'none'],
        ];

        foreach (array_keys($sent) as $type) {
            $this->patch(self::COURSE_PAGE, [...$form, 'pay' => [...$form['pay'], ...$every, 'type' => $type]])->assertRedirect(self::COURSE_PAGE);
        }

        $this->assertSame(array_values($sent), array_column($this->api->callsTo('PUT', self::COURSE_PATH.'/payArrangement'), 'body'));
        $this->assertSame([], $this->api->callsTo('PATCH', self::COURSE_PATH), 'The course\'s own fields left as drawn are not sent.');
    }

    public function test_a_person_who_may_set_the_pay_alone_opens_the_courses_edit_with_its_own_fields_disabled_and_sends_the_pay_alone(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));
        $this->api->answer('PUT', self::COURSE_PATH.'/payArrangement', 200, self::arrangement([...self::flat(), 'amount' => ['amount' => 6000, 'currency' => 'USD']]));

        $html = (string) $this->get(self::COURSE_PAGE)->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'fieldset[data-testid="courseOwnFields"]')->hasAttribute('disabled'));
        $this->assertNotNull(self::element($html, 'fieldset[data-testid="courseOwnFields"]')->querySelector('[data-testid="pricingLevelRow"]'), 'The pricing levels are drawn, disabled with the course\'s own fields.');
        $this->assertStringContainsString('data-testid="courseNoPermission">'.NoPermission::WORDS.'</div>', $html);
        $this->assertFalse(self::element($html, 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'));
        $form = self::fieldsOf($html, 'courseForm');

        $this->patch(self::COURSE_PAGE, [...$form, 'pay' => [...$form['pay'], 'flatAmount' => '60']])->assertRedirect(self::COURSE_PAGE);

        $this->assertSame(['PUT '.self::COURSE_PATH.'/payArrangement'], $this->changes());
        $this->assertSame([self::COURSE_TAG], $this->tags());
    }

    public function test_a_pay_refused_after_the_fields_saved_keeps_the_amount_typed_with_the_refusal_at_its_field(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $words = 'Enter an amount in USD.';
        $this->scriptCourse(self::arrangement(self::flat()));
        $this->api->answer('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat()), ['etag' => self::TAG_ONE, 'name' => 'Sample course two']));
        $this->api->answer('PATCH', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat()), ['etag' => self::TAG_ONE, 'name' => 'Sample course two']));
        $this->api->answer('PUT', self::COURSE_PATH.'/payArrangement', 422, self::refused('currencyRefused', $words, ['amount' => $words]));
        $this->api->answer('PUT', self::COURSE_PATH.'/payArrangement', 200, self::arrangement([...self::flat(), 'amount' => ['amount' => 7500, 'currency' => 'USD']]));
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');

        $this->from(self::COURSE_PAGE)->patch(self::COURSE_PAGE, [...$form, 'name' => 'Sample course two', 'pay' => [...$form['pay'], 'flatAmount' => '75']])->assertRedirect(self::COURSE_PAGE);

        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PUT', self::COURSE_PATH.'/payArrangement')[0]['headers']['If-Match'] ?? null);
        $page = $this->get(self::COURSE_PAGE)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'value="Sample course two"', 'name="pay[flatAmount]" value="75"', $words], false);
        $this->assertMatchesRegularExpression('#is-invalid" id="course-pay-flatAmount"#', $html, 'The refusal is at the amount.');
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html, 'The form carries the tag of the course as it now stands.');

        $this->patch(self::COURSE_PAGE, self::fieldsOf($html, 'courseForm'))->assertRedirect(self::COURSE_PAGE);

        $this->assertSame(['PATCH '.self::COURSE_PATH, 'PUT '.self::COURSE_PATH.'/payArrangement', 'PUT '.self::COURSE_PATH.'/payArrangement'], $this->changes(), 'A second press sends the pay alone, which still differs.');
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PUT', self::COURSE_PATH.'/payArrangement')[1]['headers']['If-Match'] ?? null);
    }

    public function test_a_record_with_no_pay_set_saved_as_drawn_sends_nothing(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit,
            PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement()));
        $this->api->fallback('GET', self::EVENT_PATH, 200, self::classWith(self::eventArrangement()));
        $course = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');
        $class = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::COURSE_PAGE, $course)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch(self::EVENT_PAGE, $class)->assertSessionHas('admin.done', 'Nothing was changed.');

        $this->assertSame('flat', $course['pay']['type'] ?? null, 'Nothing set opens on a flat fee.');
        $this->assertSame([], $this->changes(), 'The flat fee it opens on is not sent unless it is typed in.');
    }

    public function test_a_course_reads_no_from_the_course_posted_anyway(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');

        $this->patch(self::COURSE_PAGE, [...$form, 'pay' => [...$form['pay'], 'fromCourse' => '1']])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->from(self::COURSE_PAGE)->patch(self::COURSE_PAGE, [...$form, 'pay' => ['drawn' => $form['pay']['drawn'], 'currency' => 'USD', 'fromCourse' => '1', 'flatAmount' => '12.345']])
            ->assertRedirect(self::COURSE_PAGE);

        $this->assertSame([], $this->changes(), 'The box neither changes the group nor passes over its faults.');
        $this->get(self::COURSE_PAGE)->assertOk()->assertSee('Choose a type.');
    }

    public function test_a_picture_refused_with_only_the_pay_changed_keeps_the_pay_typed(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $words = 'This file is not a picture that can be used.';
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));
        $this->api->answer('PUT', self::COURSE_PATH.'/picture', 422, self::refused('fileRefused', $words));
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');

        $this->from(self::COURSE_PAGE)->patch(self::COURSE_PAGE, [...$form, 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture"),
            'pay' => [...$form['pay'], 'flatAmount' => '75']])->assertRedirect(self::COURSE_PAGE);

        $this->assertSame(['PUT '.self::COURSE_PATH.'/picture'], $this->changes(), 'The pay is not sent after the picture is refused.');
        $page = $this->get(self::COURSE_PAGE)->assertOk();
        $page->assertSeeInOrder([$words, 'name="pay[flatAmount]" value="75"'], false)->assertDontSee('data-testid="othersSaved"', false);
    }

    public function test_a_pay_refused_after_the_picture_saved_says_the_other_changes_were_saved(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $words = 'Enter an amount in USD.';
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));
        $this->api->answer('PUT', self::COURSE_PATH.'/picture', 200, self::courseWith(self::arrangement(self::flat()), ['etag' => self::TAG_ONE]));
        $this->api->answer('PUT', self::COURSE_PATH.'/payArrangement', 422, self::refused('currencyRefused', $words, ['amount' => $words]));
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');

        $this->patch(self::COURSE_PAGE, [...$form, 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture"),
            'pay' => [...$form['pay'], 'flatAmount' => '75']])->assertRedirect(self::COURSE_PAGE);

        $this->assertSame(['PUT '.self::COURSE_PATH.'/picture', 'PUT '.self::COURSE_PATH.'/payArrangement'], $this->changes());
        $this->assertSame([self::COURSE_TAG, self::TAG_ONE], $this->tags(), 'The pay goes with the tag the picture answered.');
        $this->get(self::COURSE_PAGE)->assertOk()
            ->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'name="pay[flatAmount]" value="75"', $words], false);
    }

    public function test_a_tax_class_posted_anyway_by_a_person_who_may_not_manage_the_course_is_answered_as_its_disabled_select_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit, PermissionKey::MoneyTaxClassEdit);

        $this->patch(self::COURSE_PAGE, ['etag' => self::COURSE_TAG, 'drawn' => ['taxClasses' => ['classSeat' => '', 'materialsFee' => '']],
            'taxClasses' => ['classSeat' => 'supplies', 'materialsFee' => 'supplies'], 'advisedBy' => 'The accountant',
            'pay' => ['drawn' => 'flat|50.00|class', 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '75', 'per' => 'class']])
            ->assertRedirect(self::COURSE_PAGE)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'Not even the pay, which the person may set, is sent: no part of the save is left out without a word.');
    }

    public function test_an_amount_that_cannot_be_read_sends_nothing(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::COURSE_PATH, 200, self::courseWith(self::arrangement(self::flat())));
        $form = self::fieldsOf((string) $this->get(self::COURSE_PAGE)->assertOk()->getContent(), 'courseForm');

        $this->from(self::COURSE_PAGE)->patch(self::COURSE_PAGE, [...$form, 'name' => 'Sample course two', 'pay' => [...$form['pay'], 'flatAmount' => '12.345']])->assertRedirect(self::COURSE_PAGE);

        $this->assertSame([], $this->changes());
        $page = $this->get(self::COURSE_PAGE)->assertOk();
        $page->assertSee('Enter an amount, such as 25.00, with at most 2 decimal places.')->assertSee('name="pay[flatAmount]" value="12.345"', false)->assertSee('value="Sample course two"', false);
    }

    public function test_a_classs_edit_draws_the_group_after_access_with_from_the_course_first_and_each_instructors_percent(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->scriptEvent(self::eventArrangement(['type' => 'hourly', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'hours' => 'taught', 'fromCourse' => true,
            'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]));

        $page = $this->get(self::EVENT_PAGE);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="pricesAndSeats"', 'data-testid="eventEditAccess"', '<legend class="form-label">Instructor pay</legend>', 'From the course', 'Type', 'Percent for each instructor', 'They must total 100.', 'Ann Teacher', 'Bo Teacher', 'data-testid="listingChoices"'], false);
        $this->assertMatchesRegularExpression('#name="pay\[fromCourse\]" value="1" checked[^>]*data-testid="payFromCourseChoice"#', $html);
        $this->assertSame('pay[fromCourse]:', self::element($html, '[data-testid="payOwnFields"]')->getAttribute('data-mh-shown-when'), 'The fields hide while the class follows its course.');
        $page->assertSee('name="pay[type]" value="hourly" required checked', false)->assertSee('name="pay[hourlyAmount]" value="25.00"', false);
        $page->assertSee('name="pay[shares]['.A::id('ann').']" value="50"', false)->assertSee('name="pay[shares]['.A::id('bo').']" value="50"', false);
    }

    public function test_a_classs_save_sends_the_facts_and_then_the_pay_with_the_tag_the_facts_answered(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $arrangement = self::eventArrangement([...self::flat(), 'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]);
        $this->api->fallback('GET', self::EVENT_PATH, 200, self::classWith($arrangement));
        $form = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::EVENT_PAGE, $form)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->assertSame([], $this->changes(), 'A group left as drawn sends nothing.');

        $this->api->answer('PATCH', self::EVENT_PATH, 200, self::classWith($arrangement, ['etag' => self::TAG_ONE]));
        $this->api->answer('PUT', self::EVENT_PATH.'/payArrangement', 200, $arrangement);
        $this->patch(self::EVENT_PAGE, [...$form, 'note' => 'Bring gloves.', 'pay' => [...$form['pay'], 'flatAmount' => '60',
            'shares' => [A::id('ann') => '70', A::id('bo') => '30']]])->assertRedirect(self::EVENT_PAGE)->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertSame(['PATCH '.self::EVENT_PATH, 'PUT '.self::EVENT_PATH.'/payArrangement'], $this->changes());
        $this->assertSame([self::EVENT_TAG, self::TAG_ONE], $this->tags(), 'The pay goes with the tag the facts answered.');
        $this->assertSame(['type' => 'flat', 'amount' => ['amount' => 6000, 'currency' => 'USD'], 'per' => 'class',
            'shares' => [['personId' => A::id('ann'), 'percent' => 70], ['personId' => A::id('bo'), 'percent' => 30]]], $this->api->callsTo('PUT', self::EVENT_PATH.'/payArrangement')[0]['body'] ?? null);
    }

    public function test_from_the_course_clears_the_classs_own_and_unticking_it_sets_one_of_the_classs_own(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->scriptEvent(self::eventArrangement(self::flat()));
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'fromCourse' => true]));
        $this->api->answer('DELETE', self::EVENT_PATH.'/payArrangement', 200, self::eventArrangement([...self::flat(), 'fromCourse' => true]));
        $this->api->answer('PUT', self::EVENT_PATH.'/payArrangement', 200, self::eventArrangement(self::flat()));
        $own = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');
        $following = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');
        $this->assertArrayNotHasKey('fromCourse', $own['pay'], 'A class with its own draws the box unticked.');
        $this->assertSame('1', $following['pay']['fromCourse'] ?? null);

        $this->patch(self::EVENT_PAGE, [...$own, 'pay' => [...$own['pay'], 'fromCourse' => '1', 'flatAmount' => 'not read']])->assertRedirect(self::EVENT_PAGE);
        $this->patch(self::EVENT_PAGE, [...$following, 'pay' => array_diff_key($following['pay'], ['fromCourse' => true])])->assertRedirect(self::EVENT_PAGE);

        $this->assertSame(['DELETE '.self::EVENT_PATH.'/payArrangement', 'PUT '.self::EVENT_PATH.'/payArrangement'], $this->changes());
        $this->assertSame(['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'class'], $this->api->callsTo('PUT', self::EVENT_PATH.'/payArrangement')[0]['body'] ?? null, 'Unticked, the course\'s arrangement drawn becomes the class\'s own.');
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('DELETE', self::EVENT_PATH.'/payArrangement')[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_pay_refused_after_the_facts_saved_keeps_the_amounts_and_percents_typed_and_says_the_other_changes_were_saved(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $words = 'The percents must total 100.';
        $arrangement = self::eventArrangement([...self::flat(), 'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]);
        $this->scriptEvent($arrangement);
        $this->scriptEvent($arrangement, ['etag' => self::TAG_ONE], ['note' => 'Bring gloves.']);
        $this->api->answer('PATCH', self::EVENT_PATH, 200, self::classWith($arrangement, ['etag' => self::TAG_ONE], ['note' => 'Bring gloves.']));
        $this->api->answer('PUT', self::EVENT_PATH.'/payArrangement', 422, self::refused('unknownReference', $words, ['shares' => $words]));
        $form = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::EVENT_PAGE, [...$form, 'note' => 'Bring gloves.', 'pay' => [...$form['pay'], 'type' => 'perAttendee', 'perAttendeeAmount' => '7.25',
            'shares' => [A::id('ann') => '80', A::id('bo') => '30']]])->assertRedirect(self::EVENT_PAGE);

        $page = $this->get(self::EVENT_PAGE)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'Bring gloves.</textarea>', 'name="pay[type]" value="perAttendee" required checked',
            'name="pay[perAttendeeAmount]" value="7.25"', 'name="pay[shares]['.A::id('ann').']" value="80"', 'name="pay[shares]['.A::id('bo').']" value="30"', $words], false);
        $this->assertMatchesRegularExpression('#is-invalid" id="eventFacts-pay-share-0"#', $html, 'The refusal is at the percents.');
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html, 'The form carries the tag of the class as it now stands.');
        $page->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_a_percent_that_is_not_a_whole_number_sends_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::EVENT_PATH, 200, self::classWith(self::eventArrangement([...self::flat(), 'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]])));
        $form = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');

        $this->from(self::EVENT_PAGE)->patch(self::EVENT_PAGE, [...$form, 'note' => 'Bring gloves.', 'pay' => [...$form['pay'], 'shares' => [A::id('ann') => '66.5', A::id('bo') => '33.5']]])
            ->assertRedirect(self::EVENT_PAGE);

        $this->assertSame([], $this->changes(), 'Nothing is sent, the facts included.');
        $this->get(self::EVENT_PAGE)->assertOk()->assertSeeInOrder(['name="pay[shares]['.A::id('ann').']" value="66.5"', PayArrangementInput::SHARES_FAULT], false);
    }

    public function test_the_pay_is_sent_only_for_a_class_as_read_that_the_save_keeps_a_class(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::EVENT_PATH, 200, self::classWith(self::eventArrangement(self::flat())));
        $this->api->fallback('PATCH', self::EVENT_PATH, 200, self::classWith(self::eventArrangement(self::flat()), ['etag' => self::TAG_ONE]));
        $form = self::fieldsOf((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'eventFactsForm');
        $pay = [...$form['pay'], 'flatAmount' => '60'];

        $this->patch(self::EVENT_PAGE, [...$form, 'courseId' => 'none', 'title' => 'Open evening', 'pay' => $pay])->assertRedirect(self::EVENT_PAGE);
        $this->patch(self::EVENT_PAGE, [...$form, 'drawn' => [...$form['drawn'], 'courseId' => 'none'], 'note' => 'Bring gloves.', 'pay' => $pay])->assertRedirect(self::EVENT_PAGE);

        $this->assertSame(['PATCH '.self::EVENT_PATH, 'PATCH '.self::EVENT_PATH], $this->changes(), 'A class made a general event, and a form drawn for a general event, send no pay.');
    }

    public function test_a_class_submitted_with_no_pay_set_draws_the_group_to_set_it_once(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $kept = self::eventArrangement(['shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]);
        $this->api->fallback('GET', self::EVENT_PATH, 200, self::classWith($kept, ['state' => 'published', 'publishedAt' => self::at('-3 days')], ['attendanceSubmittedAt' => self::at('-1 hour')]));
        $this->api->answer('PUT', self::EVENT_PATH.'/payArrangement', 200, self::eventArrangement([...self::flat(), 'shares' => [self::share('ann', 'Ann Teacher', 60), self::share('bo', 'Bo Teacher', 40)]]));

        $html = (string) $this->get(self::EVENT_PAGE)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<button[^>]*data-mh-record-save[^>]*data-testid="save"#', $html);

        $this->assertFalse(self::element($html, 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="paySetOnce">'.e(PayArrangementWords::SET_ONCE).'</p>', $html);
        $this->assertStringNotContainsString('pay[fromCourse]', $html, 'A course\'s arrangement never reaches a class already submitted.');
        $form = self::fieldsOf($html, 'eventFactsForm');

        $this->patch(self::EVENT_PAGE, $form)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch(self::EVENT_PAGE, [...$form, 'pay' => [...$form['pay'], 'flatAmount' => '80', 'shares' => [A::id('ann') => '60', A::id('bo') => '40']]])
            ->assertRedirect(self::EVENT_PAGE)->assertSessionHas('admin.done', 'The event was changed.');

        $this->assertSame(['PUT '.self::EVENT_PATH.'/payArrangement'], $this->changes());
        $this->assertSame(['type' => 'flat', 'amount' => ['amount' => 8000, 'currency' => 'USD'], 'per' => 'class',
            'shares' => [['personId' => A::id('ann'), 'percent' => 60], ['personId' => A::id('bo'), 'percent' => 40]]], $this->api->callsTo('PUT', self::EVENT_PATH.'/payArrangement')[0]['body'] ?? null);
    }

    public function test_for_an_event_of_a_run_the_group_is_for_this_event_alone_and_a_range_sends_no_pay(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $run = self::classWith(self::eventArrangement(self::flat()), [
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 4, 'people' => 0], 'allEvents' => ['events' => 4, 'people' => 0]],
        ]);
        $this->api->fallback('GET', self::EVENT_PATH, 200, $run);
        $this->api->fallback('PATCH', self::EVENT_PATH, 200, $run);
        $this->api->fallback('PUT', self::EVENT_PATH.'/payArrangement', 200, self::eventArrangement(self::flat()));
        $words = 'Give a shorter note.';

        $html = (string) $this->get(self::EVENT_PAGE)->assertOk()->getContent();

        $off = self::element($html, 'fieldset[data-testid="instructorPayForRange"]');
        $this->assertTrue($off->hasAttribute('disabled'));
        $this->assertSame('range:thisAndFollowing allEvents', $off->getAttribute('data-mh-shown-when'));
        $this->assertStringContainsString(PayArrangementWords::THIS_EVENT_ONLY, (string) $off->textContent);
        $group = self::element($html, 'fieldset[data-testid="instructorPayGroup"]');
        $this->assertSame('range:thisEvent', $group->getAttribute('data-mh-shown-when'));
        $this->assertFalse($group->hasAttribute('disabled'));
        $form = self::fieldsOf($html, 'eventFactsForm');
        $form['note'] = 'Bring gloves.';
        $form['pay']['flatAmount'] = '60';

        $this->patch(self::EVENT_PAGE, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'The events were changed.');
        $this->assertSame([], $this->api->callsTo('PUT', self::EVENT_PATH.'/payArrangement'), 'A range sends no pay.');

        $this->patch(self::EVENT_PAGE, [...$form, 'range' => 'thisEvent'])->assertSessionHas('admin.done', 'The event was changed.');
        $this->assertCount(1, $this->api->callsTo('PUT', self::EVENT_PATH.'/payArrangement'));

        $this->api->answer('PATCH', self::EVENT_PATH, 400, self::refused('malformed', $words, ['note' => $words]));
        $this->patch(self::EVENT_PAGE, [...$form, 'range' => 'allEvents'])->assertRedirect(self::EVENT_PAGE);
        $this->assertTrue(self::element((string) $this->get(self::EVENT_PAGE)->assertOk()->getContent(), 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'), 'With script off the group is drawn disabled while another range is chosen.');
    }

    public function test_a_classs_group_is_disabled_and_not_sent_without_the_permission_and_left_out_once_its_attendance_is_submitted(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView);
        $this->scriptForms();
        $this->scriptEvent(self::eventArrangement(self::flat()));
        $this->scriptEvent(self::eventArrangement(self::flat()), ['state' => 'published', 'publishedAt' => self::at('-3 days')], ['attendanceSubmittedAt' => self::at('-1 hour')]);
        $this->scriptEvent(self::eventArrangement(), ['state' => 'canceled', 'publishedAt' => self::at('-3 days')], ['cancellation' => ['canceledAt' => self::at('-1 hour'), 'reason' => 'The instructor is ill.']]);
        $this->api->answer('PATCH', self::EVENT_PATH, 200, self::classWith(self::eventArrangement(self::flat())));

        $html = (string) $this->get(self::EVENT_PAGE)->assertOk()->getContent();
        $submitted = (string) $this->get(self::EVENT_PAGE)->assertOk()->getContent();
        $canceled = (string) $this->get(self::EVENT_PAGE)->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="instructorPayNoPermission">'.NoPermission::WORDS.'</div>', $html);
        $this->assertStringNotContainsString('data-testid="instructorPayGroup"', $submitted, 'A class whose attendance is submitted with pay set cannot change its pay.');
        $this->assertStringNotContainsString('data-testid="instructorPayGroup"', $canceled, 'A canceled class cannot change its pay, though none was set.');
        $form = self::fieldsOf($html, 'eventFactsForm');
        $this->assertArrayNotHasKey('pay', $form);

        $this->patch(self::EVENT_PAGE, [...$form, 'note' => 'Bring gloves.', 'pay' => ['drawn' => 'flat|50.00|class', 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '75', 'per' => 'class']])
            ->assertRedirect(self::EVENT_PAGE)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->changes(), 'A group sent anyway is answered as the disabled group, and nothing of the save is sent.');
    }

    public function test_a_person_who_may_set_the_pay_alone_opens_the_classs_edit_with_its_own_fields_disabled_and_sends_the_pay_alone(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptForms();
        $this->api->fallback('GET', self::EVENT_PATH, 200, self::classWith(self::eventArrangement(self::flat())));
        $this->api->answer('PUT', self::EVENT_PATH.'/payArrangement', 200, self::eventArrangement(self::flat()));

        $html = (string) $this->get(self::EVENT_PAGE)->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'fieldset[data-testid="eventOwnFields"]')->hasAttribute('disabled'));
        $this->assertTrue(self::element($html, 'fieldset[data-testid="eventOwnFieldsAfter"]')->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="eventNoPermission">'.NoPermission::WORDS.'</div>', $html);
        $this->assertFalse(self::element($html, 'fieldset[data-testid="instructorPayGroup"]')->hasAttribute('disabled'));
        $form = self::fieldsOf($html, 'eventFactsForm');

        $this->patch(self::EVENT_PAGE, [...$form, 'pay' => [...$form['pay'], 'per' => 'meeting']])->assertRedirect(self::EVENT_PAGE);

        $this->assertSame(['PUT '.self::EVENT_PATH.'/payArrangement'], $this->changes());
        $this->assertSame([self::EVENT_TAG], $this->tags());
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
     * The tag each call that changes something was sent with, in order.
     *
     * @return list<?string>
     */
    private function tags(): array
    {
        return array_values(array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null,
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    /**
     * What a form drawn in a page sends as it stands: every field it holds that is not disabled, a box
     * only where ticked, a select's chosen option, a text area's text, read from the page as the browser
     * reads it.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The form's `data-testid`.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html, string $testid): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="'.$testid.'"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $type === 'file' || $type === 'submit'
                || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * The one element of a page that a selector finds.
     *
     * @param  string  $html  The page.
     * @param  string  $selector  The selector.
     */
    private static function element(string $html, string $selector): Element
    {
        $element = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        self::assertNotNull($element, 'The page draws '.$selector.'.');

        return $element;
    }
}
