<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Middleware\AnswerModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The instructor's cards on the page of classes (docs/design.md POR-12, EVT-18, CERT-11), with the client
 * faked: the head's link to Your pay, the cards' order under the practice class, each card drawn and not, a requested course with how
 * many want it, a coming class of a course taught kept and one of another dropped, an open offer with
 * Withdraw, Offer to teach for a course and for a class with each call's body and key, the first date
 * required and a refusal kept on the form, the page with script off, Mark active and Mark not active, a
 * value refused with no call, a press's refusal at the top, and each read refused in its card.
 */
final class TeachingBoardTest extends PortalTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** The listing of courses. */
    private const string COURSES = '/api/v1/courses';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    /**
     * Sign in a person who teaches, with their second factor live.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * Forget what was scripted for the last page and sign the person in again, so a test can draw the
     * page a second time from its own answers.
     */
    private function drawAgain(): void
    {
        $this->api->forgetAnswers();
        $this->asANewRequest();
        $this->signInTeaching();
    }

    /**
     * A course as listCourses answers it to one of its instructors.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  bool  $active  Whether the person is active for it.
     * @param  ?array<string, mixed>  $demand  Its demand; null where the server gives none.
     * @return array<string, mixed>
     */
    private static function course(string $word, string $name, bool $active = true, ?array $demand = null): array
    {
        $course = [
            'id' => A::id($word),
            'etag' => '"r91d85826378750229087405325c230cd"', 'name' => $name, 'description' => "A sample course.\n", 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'agreementsAsked' => false, 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'pricingLevelChangeHoursBefore' => null, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false, 'lastClass' => null, 'nextClass' => null,
            'yours' => ['classRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => $active], 'instructorApplication' => null, 'mayApply' => false],
            'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];

        return $demand === null ? $course : ['etag' => '"r3acc14127e59323583db0fa91e84229c"', ...$course, 'demand' => $demand];
    }

    /**
     * A course's demand, in numbers.
     *
     * @param  int  $total  How many people want it.
     * @param  bool  $needsTeacher  Whether it needs a teacher.
     * @return array<string, mixed>
     */
    private static function demand(int $total, bool $needsTeacher = true): array
    {
        return [
            'total' => $total, 'requestCount' => $total, 'expiringCount' => 0, 'weekdays' => ['monday' => $total], 'timesOfDay' => ['evening' => $total], 'waitlistCount' => 0,
            'recentClassCount' => 0, 'recentClassesWaiting' => 0, 'openOfferCount' => 0, 'needsTeacher' => $needsTeacher, 'notMeetingDemand' => false,
        ];
    }

    /**
     * A coming class with no instructor, as listEvents answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  string  $courseWord  Its course's word.
     * @param  string  $days  When its first meeting starts, from now ("+3 days").
     * @return array<string, mixed>
     */
    private function coming(string $word, string $title, string $courseWord, string $days): array
    {
        return C::event($word, $title, $this->now->modify($days)->setTime(18, 0), ['course' => ['id' => A::id($courseWord), 'etag' => '"r720f057087c5599ade5e7f179d64c706"', 'name' => 'Sample course'], 'instructors' => []]);
    }

    /**
     * An open offer to teach, as the person's list of offers answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $courseWord  Its course's word.
     * @param  ?string  $eventWord  Its class's word; null for an offer for the course.
     * @return array<string, mixed>
     */
    private function offer(string $word, string $courseWord, ?string $eventWord = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r91d85826378750229087405325c230cd"', 'course' => ['id' => A::id($courseWord), 'etag' => '"r720f057087c5599ade5e7f179d64c706"', 'name' => 'Sample course'],
            'event' => $eventWord === null ? null : ['id' => A::id($eventWord), 'etag' => '"r85b52a62e6708b312574ccf83d7e5be9"', 'title' => 'Sample class', 'startsAt' => $this->now->modify('+3 days')->format(C::MOMENT)],
            'starts' => $eventWord === null ? [$this->now->modify('+10 days')->format(C::MOMENT)] : [], 'note' => null, 'status' => 'open',
            'createdAt' => $this->now->modify('-1 day')->format(C::MOMENT), 'endedAt' => null,
        ];
    }

    /**
     * Script the page's reads: no class taught, then the courses, the offers and the classes that need a teacher.
     *
     * @param  list<array<string, mixed>>  $courses  The courses the person is an instructor of.
     * @param  list<array<string, mixed>>  $offers  Their open offers.
     * @param  list<array<string, mixed>>  $coming  The coming classes with no instructor.
     */
    private function scriptBoard(array $courses, array $offers = [], array $coming = []): void
    {
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', self::COURSES, 200, A::list($courses));
        $this->api->answer('GET', $this->offersPath(), 200, A::list($offers));
        $this->api->answer('GET', '/api/v1/events', 200, A::list($coming));
    }

    /**
     * The person's offers to teach.
     */
    private function offersPath(): string
    {
        return '/api/v1/people/'.$this->personId.'/teachingOffers';
    }

    /**
     * One card of the page, by its test id.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testid  The card's test id.
     */
    private static function cardOf(TestResponse $page, string $testid): string
    {
        $found = preg_match('#<section[^>]*data-testid="'.$testid.'"[^>]*>(.*?)</section>#s', (string) $page->getContent(), $card);
        self::assertSame(1, $found, 'The card '.$testid.' is drawn.');

        return $card[1];
    }

    public function test_the_cards_stand_under_classes_with_the_practice_class_first_and_read_the_persons_own(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::course('wood', 'Woodshop basics')]);

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeInOrder(['data-testid="teachingClasses"', 'data-testid="practiceClass"', 'data-testid="needTeacher"', 'data-testid="coursesYouTeach"'], false);
        $courses = $this->api->callsTo('GET', self::COURSES)[0]['query'];
        $this->assertSame([$this->personId, '100'], [$courses['instructorId'], (string) $courses['limit']]);
        $offers = $this->api->callsTo('GET', $this->offersPath())[0]['query'];
        $this->assertSame(['open', '100'], [$offers['status'], (string) $offers['limit']]);
        $events = $this->api->callsTo('GET', '/api/v1/events');
        $this->assertCount(3, $events);
        $this->assertSame([$this->now->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')], [$events[2]['query']['from'], $events[2]['query']['until']]);
        $this->assertContains($events[2]['query']['needsTeacher'], ['true', true, '1']);
        $this->assertSeeEmptyNeeds($page);
    }

    /**
     * Assert the card of what needs a teacher says it has none.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private function assertSeeEmptyNeeds(TestResponse $page): void
    {
        $this->assertStringContainsString('No classes need a teacher', self::cardOf($page, 'needTeacher'));
    }

    public function test_the_head_links_a_teacher_to_their_pay(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::course('wood', 'Woodshop basics')]);

        $this->get('/portal/classes')->assertOk()->assertSee('<a class="btn btn-outline-primary" href="http://localhost/portal/teaching/pay" data-testid="yourPay">Your pay</a>', false);
    }

    public function test_the_page_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $this->assertControlsDisabledNotLeftOut('/portal/classes', [], function (): void {
            $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
            $this->scriptBoard([self::course('wood', 'Woodshop basics')]);
        });
    }

    public function test_neither_card_is_drawn_for_a_person_on_no_courses_list(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', self::COURSES, 200, A::list([]));

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSee('data-testid="practiceClass"', false)->assertDontSee('data-testid="needTeacher"', false)->assertDontSee('data-testid="coursesYouTeach"', false);
        $this->assertCount(0, $this->api->callsTo('GET', $this->offersPath()));
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/events'));
    }

    public function test_a_requested_course_says_how_many_want_it_and_a_course_without_its_demand_has_no_row(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([
            self::course('laser', 'Laser cutting', true, self::demand(3)),
            self::course('lathe', 'Metal lathe'),
            self::course('weld', 'Welding basics', true, self::demand(1)),
            self::course('wood', 'Woodshop basics', true, self::demand(4, false)),
        ]);

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'needTeacher');

        $this->assertSame(2, substr_count($card, 'data-testid="needTeacherRow"'));
        $this->assertMatchesRegularExpression('#Laser cutting</span>\s*<span class="badge bg-warning-lt" data-testid="needRequested">Requested</span>\s*<span class="d-block text-secondary" data-testid="needLine">3 people want it</span>#', $card);
        $this->assertStringContainsString('1 person wants it', $card);
        $this->assertStringNotContainsString('Metal lathe', $card);
        $this->assertStringNotContainsString('Woodshop basics', $card);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/offers/new?courseId='.A::id('laser').'" data-mh-modal data-mh-target="'.ShowClasses::BOARD.'" data-testid="offerToTeach">Offer to teach</a>', $card);
    }

    public function test_a_coming_class_of_a_course_taught_is_kept_with_when_and_where_and_one_of_another_course_is_dropped(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::course('laser', 'Laser cutting', true, self::demand(2))], [], [
            $this->coming('later', 'Laser cutting on Friday', 'laser', '+5 days'),
            $this->coming('other', 'Pottery for all', 'pottery', '+1 day'),
            $this->coming('sooner', 'Laser cutting on Monday', 'laser', '+2 days'),
        ]);

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'needTeacher');

        $this->assertStringNotContainsString('Pottery for all', $card);
        $sooner = $this->now->modify('+2 days')->format('D j F').', 6:00 pm · Area one';
        $this->assertMatchesRegularExpression('#Laser cutting</span>.*Laser cutting on Monday</span>\s*<span class="badge bg-secondary-lt" data-testid="needScheduled">Scheduled</span>\s*<span class="d-block text-secondary" data-testid="needLine">'.preg_quote($sooner, '#').'</span>.*Laser cutting on Friday#s', $card);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/offers/new?eventId='.A::id('sooner').'"', $card);
    }

    public function test_an_open_offer_marks_its_row_you_offered_with_withdraw_which_withdraws_it(): void
    {
        $this->signInTeaching();
        $this->scriptBoard(
            [self::course('laser', 'Laser cutting', true, self::demand(2)), self::course('weld', 'Welding basics', true, self::demand(1))],
            [$this->offer('courseOffer', 'laser'), $this->offer('classOffer', 'laser', 'sooner')],
            [$this->coming('sooner', 'Laser cutting on Monday', 'laser', '+2 days')],
        );

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'needTeacher');

        $this->assertSame(2, substr_count($card, 'data-testid="youOffered">You offered</span>'));
        $this->assertSame(1, substr_count($card, 'data-testid="offerToTeach"'), 'Welding basics alone offers Offer to teach.');
        $this->assertStringContainsString('action="http://localhost/portal/teaching/offers/'.A::id('courseOffer').'"', $card);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/offers/'.A::id('classOffer').'"', $card);
        $this->assertStringContainsString('Withdraw your offer?', $card);

        $this->api->answer('DELETE', '/api/v1/teachingOffers/'.A::id('courseOffer'), 200, ['etag' => '"r725e977fe0db587b9705f1ca622fddf8"', ...$this->offer('courseOffer', 'laser'), 'status' => 'withdrawn', 'endedAt' => $this->now->format(C::MOMENT)]);
        $this->delete('/portal/teaching/offers/'.A::id('courseOffer'), ['etag' => self::TAG])->assertStatus(303)->assertRedirect(url('/portal/classes'));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/teachingOffers/'.A::id('courseOffer')));

        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting', true, self::demand(2))]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Offer withdrawn</div>', false);
    }

    public function test_offer_to_teach_for_a_course_starts_with_one_date_required_and_sends_those_given_with_the_note_and_the_key(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', self::COURSES.'/'.A::id('laser'), 200, self::course('laser', 'Laser cutting'));

        $form = $this->get('/portal/teaching/offers/new?courseId='.A::id('laser'))->assertOk();

        $form->assertSeeTextInOrder(['Offer to teach', 'Laser cutting', 'Dates you can teach', 'Date', 'Remove', '+ Add date', 'Note', 'Send']);
        $drawn = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $form->getContent());
        $this->assertSame(1, substr_count($drawn, 'type="datetime-local"'), 'One date to start.');
        $this->assertMatchesRegularExpression('#name="starts\[0\]"\s+value=""\s+required#', $drawn);
        $this->assertDoesNotMatchRegularExpression('#name="starts\[__place__\]"\s+value=""\s+required#', (string) $form->getContent(), 'A date added is not required.');

        $this->api->answer('POST', $this->offersPath(), 201, $this->offer('made', 'laser'));
        $first = $this->now->modify('+10 days')->setTime(18, 0);
        $third = $this->now->modify('+17 days')->setTime(18, 30);
        $this->post('/portal/teaching/offers', ['idempotencyKey' => str_repeat('o', 32), 'courseId' => A::id('laser'), 'starts' => [0 => $first->format('Y-m-d\TH:i'), 1 => '', 3 => $third->format('Y-m-d\TH:i')], 'note' => ' Evenings suit me. '])
            ->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $call = $this->api->callsTo('POST', $this->offersPath())[0];
        $this->assertSame(['courseId' => A::id('laser'), 'starts' => [$first->format(C::MOMENT), $third->format(C::MOMENT)], 'note' => 'Evenings suit me.'], $call['body']);
        $this->assertSame(str_repeat('o', 32), $call['headers']['Idempotency-Key']);
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Offer sent</div>', false);
    }

    public function test_with_script_off_add_date_sends_nothing_and_draws_the_dates_typed_and_one_more(): void
    {
        $this->signInTeaching();
        $this->api->fallback('GET', self::COURSES.'/'.A::id('laser'), 200, self::course('laser', 'Laser cutting'));
        $first = $this->now->modify('+10 days')->setTime(18, 0)->format('Y-m-d\TH:i');
        $back = url('/portal/teaching/offers/new?courseId='.A::id('laser'));

        $this->post('/portal/teaching/offers', ['idempotencyKey' => str_repeat('o', 32), 'courseId' => A::id('laser'), 'starts' => [$first], 'mhRepeater' => 'add starts'])->assertRedirect($back);

        $this->assertSame([], $this->api->callsTo('POST', $this->offersPath()), 'Add sends nothing.');
        $form = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/portal/teaching/offers/new?courseId='.A::id('laser'))->assertOk()->getContent());
        $this->assertSame(2, substr_count($form, 'type="datetime-local"'), 'The date typed, and one more.');
        $this->assertMatchesRegularExpression('#name="starts\[0\]"\s+value="'.$first.'"#', $form);
    }

    public function test_offer_to_teach_for_a_class_asks_no_date_and_sends_the_class_alone(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events/'.A::id('sooner'), 200, $this->coming('sooner', 'Laser cutting on Monday', 'laser', '+2 days'));

        $form = $this->get('/portal/teaching/offers/new?eventId='.A::id('sooner'))->assertOk();

        $form->assertSeeTextInOrder(['Offer to teach', 'Laser cutting on Monday', 'Note', 'Send'])->assertDontSeeText('Dates you can teach');
        $form->assertSee('name="eventId" value="'.A::id('sooner').'"', false);

        $this->api->answer('POST', $this->offersPath(), 201, $this->offer('made', 'laser', 'sooner'));
        $this->post('/portal/teaching/offers', ['idempotencyKey' => str_repeat('c', 32), 'eventId' => A::id('sooner'), 'note' => ''])->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $call = $this->api->callsTo('POST', $this->offersPath())[0];
        $this->assertSame(['eventId' => A::id('sooner')], $call['body']);
        $this->assertSame(str_repeat('c', 32), $call['headers']['Idempotency-Key']);
    }

    public function test_the_form_names_one_course_or_one_class(): void
    {
        $this->signInTeaching();

        $this->get('/portal/teaching/offers/new')->assertNotFound();
        $this->get('/portal/teaching/offers/new?courseId='.A::id('laser').'&eventId='.A::id('sooner'))->assertNotFound();
    }

    public function test_the_first_date_is_required_with_no_call_and_a_refusal_comes_back_on_the_form_with_what_was_typed(): void
    {
        $this->signInTeaching();
        $back = url('/portal/teaching/offers/new?courseId='.A::id('laser'));

        $this->post('/portal/teaching/offers', ['idempotencyKey' => str_repeat('o', 32), 'courseId' => A::id('laser'), 'starts' => ['', '', '', '', '']])->assertRedirect($back);
        $this->assertCount(0, $this->api->callsTo('POST', $this->offersPath()));
        $this->api->answer('GET', self::COURSES.'/'.A::id('laser'), 200, self::course('laser', 'Laser cutting'));
        $this->get('/portal/teaching/offers/new?courseId='.A::id('laser'))->assertOk()->assertSeeText('Give a date and a time you can teach.');

        $typed = $this->now->modify('+400 days')->setTime(18, 0)->format('Y-m-d\TH:i');
        $this->api->answer('POST', $this->offersPath(), 400, A::refusal('malformed', 'A date is more than a year ahead.', ['starts.0' => 'Give a date within a year.']));
        $this->post('/portal/teaching/offers', ['idempotencyKey' => str_repeat('o', 32), 'courseId' => A::id('laser'), 'starts' => [$typed, '', '', '', ''], 'note' => 'Weekends.'])->assertRedirect($back);
        $this->api->answer('GET', self::COURSES.'/'.A::id('laser'), 200, self::course('laser', 'Laser cutting'));

        $form = $this->get('/portal/teaching/offers/new?courseId='.A::id('laser'))->assertOk();
        $form->assertSeeText('A date is more than a year ahead.')->assertSeeText('Give a date within a year.');
        $form->assertSee('value="'.$typed.'"', false)->assertSee('>Weekends.</textarea>', false);
    }

    public function test_every_control_works_with_script_off(): void
    {
        $this->signInTeaching();
        $this->scriptBoard(
            [self::course('laser', 'Laser cutting', true, self::demand(2)), self::course('weld', 'Welding basics', false, self::demand(1))],
            [$this->offer('courseOffer', 'laser')],
        );

        $content = (string) $this->get('/portal/classes')->assertOk()->getContent();

        $this->assertStringContainsString('<a class="btn btn-outline-primary btn-sm" href="http://localhost/portal/teaching/offers/new?courseId='.A::id('weld').'"', $content);
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="withdrawOffer0".*?action="http://localhost/portal/teaching/offers/'.A::id('courseOffer').'" data-mh-target="'.ShowClasses::BOARD.'" >.*?name="_method" value="DELETE"#s', $content);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/teaching/courses/'.A::id('laser').'/instructor" data-mh-target="'.ShowClasses::BOARD.'">.*?name="_method" value="PATCH">\s*<input type="hidden" name="active" value="0">\s*<button type="submit"[^>]*>Mark not active</button>#s', $content);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/teaching/courses/'.A::id('weld').'/instructor" data-mh-target="'.ShowClasses::BOARD.'">.*?name="active" value="1">\s*<button type="submit"[^>]*>Mark active</button>#s', $content);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/courses/'.A::id('laser').'/text" data-mh-modal data-mh-target="'.ShowClasses::BOARD.'" data-testid="editTaughtCourse">Edit the course</a>', $content);
    }

    public function test_courses_you_teach_says_active_or_not_and_each_mark_calls_for_the_person_and_says_so(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::course('laser', 'Laser cutting'), self::course('weld', 'Welding basics', false)]);

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'coursesYouTeach');
        $this->assertMatchesRegularExpression('#Laser cutting</span>\s*<span class="badge bg-success-lt" data-testid="courseActive">Active</span>.*Welding basics</span>\s*<span class="badge bg-secondary-lt" data-testid="courseNotActive">Not active</span>#s', $card);

        $path = '/api/v1/courses/'.A::id('laser').'/instructors/'.$this->personId;
        $this->api->answer('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => false]);
        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'])->assertStatus(303)->assertRedirect(url('/portal/classes'));
        $this->assertSame(['active' => false], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting', false)]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Marked not active</div>', false);

        $this->api->answer('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => true]);
        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '1'])->assertStatus(303);
        $this->assertSame(['active' => true], $this->api->callsTo('PATCH', $path)[1]['body']);
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Marked active</div>', false);
    }

    public function test_mark_not_active_acts_in_place_redrawing_the_instructors_cards_and_saying_so(): void
    {
        $this->signInTeaching();
        $path = '/api/v1/courses/'.A::id('laser').'/instructors/'.$this->personId;
        $this->api->answer('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => false]);

        $this->call('PATCH', '/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'], [], [], InPlace::pressed(ShowClasses::BOARD, url('/portal/classes')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/classes'));
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting', false)]);
        $html = (string) $this->get('/portal/classes', InPlace::read(ShowClasses::BOARD))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#Laser cutting</span>\s*<span class="badge bg-secondary-lt" data-testid="courseNotActive">Not active</span>.*?>Mark active</button>#s', InPlace::part($html, 'teachingBoard'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Marked not active</div>', $html);
    }

    public function test_a_mark_with_another_value_is_refused_with_no_call_and_a_refusal_of_a_press_is_drawn_over_the_cards(): void
    {
        $this->signInTeaching();
        $path = '/api/v1/courses/'.A::id('laser').'/instructors/'.$this->personId;

        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => 'yes'])->assertRedirect(url('/portal/classes'));
        $this->assertCount(0, $this->api->callsTo('PATCH', $path));
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="pressRefused"', false)->assertSeeText('Choose whether you are active.');

        $this->drawAgain();
        $this->api->answer('PATCH', $path, 404, A::refusal('notFound', 'You are not an instructor of this course.'));
        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'])->assertRedirect(url('/portal/classes'));
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $page = $this->get('/portal/classes')->assertOk();
        $page->assertSeeInOrder(['data-testid="teachingClasses"', 'data-testid="pressRefused"', 'You are not an instructor of this course.', 'data-testid="coursesYouTeach"'], false);
    }

    public function test_each_read_refused_is_shown_in_its_card(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', self::COURSES, 503, A::refusal('unavailable', 'Your courses could not be read. Try again in a minute.'));
        $page = $this->get('/portal/classes')->assertOk();
        $this->assertStringContainsString('Your courses could not be read.', self::cardOf($page, 'needTeacher'));
        $this->assertStringContainsString('Your courses could not be read.', self::cardOf($page, 'coursesYouTeach'));

        $this->drawAgain();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', self::COURSES, 200, A::list([self::course('laser', 'Laser cutting')]));
        $this->api->answer('GET', $this->offersPath(), 503, A::refusal('unavailable', 'Your offers could not be read. Try again in a minute.'));
        $page = $this->get('/portal/classes')->assertOk();
        $this->assertStringContainsString('Your offers could not be read.', self::cardOf($page, 'needTeacher'));
        $this->assertStringContainsString('Laser cutting', self::cardOf($page, 'coursesYouTeach'));

        $this->drawAgain();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', self::COURSES, 200, A::list([self::course('laser', 'Laser cutting')]));
        $this->api->answer('GET', $this->offersPath(), 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 503, A::refusal('unavailable', 'The classes could not be read. Try again in a minute.'));
        $page = $this->get('/portal/classes')->assertOk();
        $this->assertStringContainsString('The classes could not be read.', self::cardOf($page, 'needTeacher'));
    }
}
