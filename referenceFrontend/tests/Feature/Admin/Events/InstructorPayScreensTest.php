<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Courses\ShowCourse;
use App\Http\Controllers\Admin\Events\ShowEvent;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The Instructor pay card of a course's page and of a class's page, and its form (docs/design.md INS-3),
 * with the client faked: the card drawn only where the answer carries the arrangement and, on an event,
 * only for a class; its line for each type and for none set; From the course; each instructor's percent
 * and Equal parts; Edit only for an admin who may set it; the form's call for each type, with the
 * percents; a refusal kept on the form; Use the course's and its call; and nothing to press once the
 * class is canceled or its attendance submitted.
 */
final class InstructorPayScreensTest extends EventsScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** The course's path on the API. */
    private const string COURSE_PATH = '/api/v1/courses/'.self::COURSE;

    /** The class's pay arrangement on the API. */
    private const string EVENT_PAY = '/api/v1/events/'.self::EVENT.'/payArrangement';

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
     * Script the class's page with this arrangement, or none given.
     *
     * @param  ?array<string, mixed>  $arrangement  The arrangement; null where the answer leaves it out.
     * @param  array<string, mixed>  $managed  Fields of the managed answer.
     * @param  array<string, mixed>  $event  Fields of its calendar part.
     */
    private function scriptEvent(?array $arrangement, array $managed = [], array $event = []): void
    {
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([...$managed, ...($arrangement === null ? [] : ['payArrangement' => $arrangement])], $event));
    }

    /**
     * Script the course's page with this arrangement, or none given.
     *
     * @param  ?array<string, mixed>  $arrangement  The arrangement; null where the answer leaves it out.
     */
    private function scriptCourse(?array $arrangement): void
    {
        $this->api->answer('GET', self::COURSE_PATH, 200, ['etag' => '"r306f8439460303a487f163b5fece79bb"', ...self::course(self::COURSE, 'Sample course'), ...($arrangement === null ? [] : ['payArrangement' => $arrangement])]);
    }

    public function test_the_course_page_draws_the_card_with_edit_only_where_the_answer_carries_the_arrangement(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptCourse(self::arrangement(self::flat()));
        $this->scriptCourse(null);

        $page = $this->get('/admin/courses/'.self::COURSE);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Instructors', 'Instructor pay', 'Flat fee: $50.00 for the class']);
        $page->assertSee('href="http://localhost/admin/courses/'.self::COURSE.'/payArrangement" data-mh-modal data-mh-target="'.ShowCourse::PAY_SAVED.'" data-testid="editInstructorPay">Edit</a>', false);
        $page->assertDontSee('From the course.')->assertDontSee('data-testid="useCoursePay"', false);

        $this->get('/admin/courses/'.self::COURSE)->assertOk()->assertSee('Sample course')->assertDontSee('data-testid="instructorPay"', false);
    }

    public function test_the_card_says_each_type_in_one_line_and_not_set(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView);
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
            $this->scriptEvent(self::eventArrangement($fields));
        }

        foreach (array_keys($lines) as $line) {
            $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('data-testid="payLine">'.e($line).'</p>', false);
        }
    }

    public function test_no_card_is_drawn_where_the_answer_leaves_the_arrangement_out_or_for_an_event_that_is_no_class(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptEvent(null);
        $this->scriptEvent(self::eventArrangement(self::flat()), [], ['type' => 'generalEvent', 'course' => null, 'title' => 'A general one']);

        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('Safety class one')->assertDontSee('data-testid="instructorPay"', false);
        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('A general one')->assertDontSee('data-testid="instructorPay"', false);
    }

    public function test_a_class_following_its_course_says_so_and_several_instructors_show_their_percents_and_equal_parts(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView);
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'fromCourse' => true, 'sharesEqual' => true, 'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]));
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'sharesEqual' => false, 'shares' => [self::share('ann', 'Ann Teacher', 70), self::share('bo', 'Bo Teacher', 30)]]));
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'shares' => [self::share('ann', 'Ann Teacher', 100)]]));

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Instructor pay', 'Flat fee: $50.00 for the class', 'From the course.', 'Ann Teacher: 50%', 'Bo Teacher: 50%', 'Equal parts']);

        $own = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $own->assertSeeInOrder(['Ann Teacher: 70%', 'Bo Teacher: 30%'])->assertDontSee('From the course.')->assertDontSee('Equal parts');

        $one = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $one->assertSee('data-testid="payLine"', false)->assertDontSee('data-testid="payShares"', false)->assertDontSee('Equal parts');
    }

    public function test_edit_and_use_the_courses_are_drawn_for_an_admin_who_may_set_it_and_use_the_courses_only_on_a_class_with_its_own(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptEvent(self::eventArrangement(self::flat()));
        $this->scriptEvent(self::eventArrangement([...self::flat(), 'fromCourse' => true]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $page->assertSee('href="http://localhost/admin/events/'.self::EVENT.'/payArrangement" data-mh-modal data-mh-target="'.ShowEvent::PAY_SAVED.'" data-testid="editInstructorPay">Edit</a>', false);
        $page->assertSee('data-testid="useCoursePay"', false)->assertSee('action="http://localhost/admin/events/'.self::EVENT.'/payArrangement"', false);

        $following = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $following->assertSee('From the course.')->assertSee('data-testid="editInstructorPay"', false)->assertDontSee('data-testid="useCoursePay"', false);
    }

    public function test_an_admin_who_may_read_the_pay_but_not_set_it_is_drawn_edit_and_use_the_courses_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView);
        $this->scriptEvent(self::eventArrangement(self::flat()));

        $plain = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $plain->assertSee('data-testid="instructorPay"', false)->assertDontSee('/payArrangement"', false);
        self::assertControlDisabled($plain, 'editInstructorPay');
        self::assertControlDisabled($plain, 'useCoursePay');
    }

    public function test_the_card_drawn_without_the_permission_to_set_the_pay_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventViewAll, PermissionKey::EventsRegistrationViewAll, PermissionKey::MoneyInstructorPayView], function (): void {
            $this->scriptEvent(self::eventArrangement(self::flat()));
            $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"rdcf0c00df4befce901f9caacdeb2f63e"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
            foreach (['registrations', 'purchases', 'waitlistEntries'] as $list) {
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/'.$list, 200, A::list([]));
            }
        });
        $this->assertControlsDisabledNotLeftOut('/admin/courses/'.self::COURSE, [PermissionKey::EventsCourseView, PermissionKey::MoneyInstructorPayView], function (): void {
            $this->scriptCourse(self::arrangement(self::flat()));
            $this->api->fallback('GET', self::COURSE_PATH.'/instructors', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/events', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/automaticChannels', 200, A::list([]));
        }, ['scheduleClass', 'addCourseChannel']);
    }

    public function test_nothing_is_offered_once_the_class_is_canceled_or_its_attendance_submitted(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptEvent(self::eventArrangement(self::flat()), ['state' => 'canceled'], ['cancellation' => ['canceledAt' => self::at('-5 minutes'), 'reason' => 'The instructor is ill.']]);
        $this->scriptEvent(self::eventArrangement(self::flat()), ['state' => 'published', 'publishedAt' => self::at('-3 days')], ['attendanceSubmittedAt' => self::at('-1 hour')]);

        $canceled = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $canceled->assertSee('The instructor is ill.')->assertSee('Flat fee: $50.00 for the class')->assertDontSee('data-testid="editInstructorPay"', false)->assertDontSee('data-testid="useCoursePay"', false);

        $submitted = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $submitted->assertDontSee('The instructor is ill.')->assertSee('Flat fee: $50.00 for the class')->assertDontSee('data-testid="editInstructorPay"', false)->assertDontSee('data-testid="useCoursePay"', false);
    }

    public function test_the_course_form_opens_on_a_flat_fee_where_nothing_is_set_and_sends_the_chosen_types_fields_alone(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptCourse(self::arrangement());
        $form = $this->get('/admin/courses/'.self::COURSE.'/payArrangement');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Instructor pay', 'Type', 'Flat fee', 'Hourly', 'Per attendee', 'Percent of fees', 'None', 'Amount', 'Paid for', 'The class', 'Each meeting',
            'Amount an hour', 'Hours', 'Scheduled', 'Taught', 'Instructors press Start class, and submitting attendance ends it.', 'Amount for each person', 'Percent', 'Count the materials fee', 'Save']);
        $form->assertSee('name="type" value="flat" checked', false)->assertSee('data-mh-shown-when="type:hourly"', false)->assertSee('data-mh-shown-when="hours:taught"', false);
        $form->assertSee('action="http://localhost/admin/courses/'.self::COURSE.'/payArrangement"', false)->assertDontSee('They must total 100.');
        $form->assertSee('<input type="hidden" name="etag" value="'.e('"rf371eb1b77066eaae54a8f29a4c8ff01"').'">', false);

        $every = ['currency' => 'USD', 'flatAmount' => '50', 'per' => 'meeting', 'hourlyAmount' => '25.50', 'hours' => 'taught', 'perAttendeeAmount' => '5', 'percent' => '60', 'materialsFeeCounts' => '1'];
        $sent = [
            'flat' => ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'meeting'],
            'hourly' => ['type' => 'hourly', 'amount' => ['amount' => 2550, 'currency' => 'USD'], 'hours' => 'taught'],
            'perAttendee' => ['type' => 'perAttendee', 'amount' => ['amount' => 500, 'currency' => 'USD']],
            'feePercent' => ['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => true],
            'none' => ['type' => 'none'],
        ];
        foreach ($sent as $type => $body) {
            $this->api->answer('PUT', self::COURSE_PATH.'/payArrangement', 200, self::arrangement($body));
            $this->put('/admin/courses/'.self::COURSE.'/payArrangement', ['etag' => self::TAG, ...$every, 'type' => $type])->assertRedirect('http://localhost/admin/courses/'.self::COURSE);
            $calls = $this->api->callsTo('PUT', self::COURSE_PATH.'/payArrangement');
            $this->assertSame($body, end($calls)['body'] ?? null, $type);
            $this->assertSame(self::TAG, end($calls)['headers']['If-Match'] ?? null, 'The arrangement goes with the course\'s tag the form sent.');
        }
    }

    public function test_the_class_form_is_filled_with_what_is_in_force_and_sends_each_instructors_percent(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptEvent(self::eventArrangement(['type' => 'hourly', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'hours' => 'taught', 'fromCourse' => true,
            'shares' => [self::share('ann', 'Ann Teacher', 50), self::share('bo', 'Bo Teacher', 50)]]));
        $form = $this->get('/admin/events/'.self::EVENT.'/payArrangement');

        self::assertAdminPage($form);
        $form->assertSee('name="type" value="hourly" checked', false)->assertSee('name="hourlyAmount" value="25.00"', false);
        $form->assertSeeInOrder(['Percent for each instructor', 'They must total 100.', 'Ann Teacher', 'Bo Teacher']);
        $form->assertSee('name="shares['.A::id('ann').']" value="50"', false)->assertSee('name="shares['.A::id('bo').']" value="50"', false);

        $this->api->answer('PUT', self::EVENT_PAY, 200, self::eventArrangement(self::flat()));
        $this->put('/admin/events/'.self::EVENT.'/payArrangement', ['etag' => self::TAG, 'currency' => 'USD', 'type' => 'flat', 'flatAmount' => '50', 'per' => 'class', 'hourlyAmount' => '25', 'hours' => 'taught',
            'shares' => [A::id('ann') => '70', A::id('bo') => '30']])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame(['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'class',
            'shares' => [['personId' => A::id('ann'), 'percent' => 70], ['personId' => A::id('bo'), 'percent' => 30]]], $this->api->callsTo('PUT', self::EVENT_PAY)[0]['body'] ?? null);
    }

    public function test_a_refusal_is_shown_on_the_form_in_the_servers_words_with_what_was_entered_kept(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->api->answer('PUT', self::EVENT_PAY, 409, self::refused('attendanceSubmitted', 'You can\'t change the instructor pay once attendance is submitted.'));
        $form = 'http://localhost/admin/events/'.self::EVENT.'/payArrangement';

        $this->from($form)->put($form, ['etag' => self::TAG, 'currency' => 'USD', 'type' => 'perAttendee', 'perAttendeeAmount' => '7.25'])->assertRedirect($form);

        $this->scriptEvent(self::eventArrangement(self::flat()));
        $again = $this->get($form)->assertOk();
        $again->assertSee('You can&#039;t change the instructor pay once attendance is submitted.', false)->assertDontSee('A developer\'s message the page never shows.');
        $again->assertSee('name="type" value="perAttendee" checked', false)->assertSee('name="perAttendeeAmount" value="7.25"', false);
    }

    public function test_use_the_courses_asks_first_and_clears_the_classs_own(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::MoneyInstructorPayView, PermissionKey::MoneyPayArrangementSet);
        $this->scriptEvent(self::eventArrangement(self::flat()));
        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSeeInOrder(['Use the course&#039;s', 'Use the course&#039;s instructor pay?', 'Use the course&#039;s'], false);

        $this->api->answer('DELETE', self::EVENT_PAY, 200, self::eventArrangement([...self::flat(), 'fromCourse' => true]));
        $this->delete('/admin/events/'.self::EVENT.'/payArrangement', ['etag' => self::TAG])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertCount(1, $this->api->callsTo('DELETE', self::EVENT_PAY));
    }
}
