<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Middleware\RespondToModal;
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
 * What an instructor reads and does on the page of classes and in Interested in teaching a course
 * (docs/design.md POR-12, EVT-18, CERT-11), with the client faked: the head's link to Your pay, Courses
 * you teach under the practice class and not drawn for a person on no course's list, an open offer under
 * its course with Withdraw, the form's first group with what the person may offer to teach and what they
 * may only apply for, an offer for a course and for a class with each call's body and key, the first date
 * required and a refusal kept on the form, Add date with script off, the page with script off, Pause my
 * teaching and Resume my teaching, a value refused with no call, a press's refusal at the top, and each
 * read refused in its card.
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
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * Forget what was scripted for the last page and sign the person in again, so a test can draw the
     * page a second time from its own answers.
     */
    private function drawAgain(): void
    {
        $this->api->forgetResponses();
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
            'descriptionText' => '', 'classReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false,
            'yours' => ['classRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => $active], 'instructorApplication' => null, 'mayApply' => false], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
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
     * Script the page's reads: no class taught, then the courses and the offers.
     *
     * @param  list<array<string, mixed>>  $courses  The courses the person is an instructor of.
     * @param  list<array<string, mixed>>  $offers  Their open offers.
     */
    private function scriptBoard(array $courses, array $offers = []): void
    {
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::practice(CarbonImmutable::now()->modify('-10 minutes'))]));
        $this->api->respond('GET', self::COURSES, 200, A::list($courses));
        $this->api->respond('GET', $this->offersPath(), 200, A::list($offers));
    }

    /**
     * Script the reads of Interested in teaching a course: the coming classes with no instructor, every
     * course, and the person's open offers.
     *
     * @param  list<array<string, mixed>>  $courses  Every course.
     * @param  list<array<string, mixed>>  $coming  The coming classes with no instructor.
     * @param  list<array<string, mixed>>  $offers  Their open offers.
     */
    private function scriptForm(array $courses, array $coming = [], array $offers = []): void
    {
        $this->api->respond('GET', '/api/v1/events', 200, A::list($coming));
        $this->api->respond('GET', self::COURSES, 200, A::list($courses));
        $this->api->respond('GET', $this->offersPath(), 200, A::list($offers));
    }

    /**
     * A course as listCourses answers it to a person not on its list of instructors.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function otherCourse(string $word, string $name): array
    {
        $course = self::course($word, $name);
        $course['yours'] = ['instructor' => null, 'mayApply' => true] + $course['yours'];

        return $course;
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

    public function test_courses_you_teach_stands_under_classes_with_the_practice_class_first_and_reads_the_persons_own(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::course('wood', 'Woodshop basics')]);

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeInOrder(['data-testid="teachingClasses"', 'data-testid="practiceClass"', 'data-testid="coursesYouTeach"'], false);
        $page->assertDontSee('data-testid="needTeacher"', false)->assertDontSee('data-testid="offerToTeach"', false);
        $courses = $this->api->callsTo('GET', self::COURSES)[0]['query'];
        $this->assertSame([$this->personId, '100'], [$courses['instructorId'], (string) $courses['limit']]);
        $offers = $this->api->callsTo('GET', $this->offersPath())[0]['query'];
        $this->assertSame(['open', '100'], [$offers['status'], (string) $offers['limit']]);
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/events'), 'The page reads no classes that need a teacher.');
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
            $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
            $this->scriptBoard([self::course('wood', 'Woodshop basics')]);
        });
    }

    public function test_neither_card_is_drawn_for_a_person_on_no_courses_list(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::practice(CarbonImmutable::now()->modify('-10 minutes'))]));
        $this->api->respond('GET', self::COURSES, 200, A::list([]));

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSee('data-testid="practiceClass"', false)->assertDontSee('data-testid="coursesYouTeach"', false);
        $this->assertCount(0, $this->api->callsTo('GET', $this->offersPath()));
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/events'));
    }

    public function test_an_open_offer_stands_under_its_course_with_withdraw_which_withdraws_it(): void
    {
        $this->signInTeaching();
        $this->scriptBoard(
            [self::course('laser', 'Laser cutting'), self::course('weld', 'Welding basics')],
            [$this->offer('courseOffer', 'laser'), $this->offer('classOffer', 'laser', 'sooner')],
        );

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'coursesYouTeach');

        [$laser, $weld] = array_slice(explode('data-testid="taughtCourse"', $card), 1);
        $this->assertSame(2, substr_count($laser, 'data-testid="openOffer"'));
        $this->assertStringContainsString('You offered: Sample class, '.$this->now->modify('+3 days')->format('D j F'), $laser);
        $this->assertStringContainsString('You offered: '.$this->now->modify('+10 days')->format('D j F, g:i a'), $laser);
        $this->assertStringNotContainsString('data-testid="openOffer"', $weld);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/offers/'.A::id('courseOffer').'"', $laser);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/offers/'.A::id('classOffer').'"', $laser);
        $this->assertStringContainsString('Withdraw your offer?', $laser);

        $this->api->respond('DELETE', '/api/v1/teachingOffers/'.A::id('courseOffer'), 200, ['etag' => '"r725e977fe0db587b9705f1ca622fddf8"', ...$this->offer('courseOffer', 'laser'), 'status' => 'withdrawn', 'endedAt' => $this->now->format(C::MOMENT)]);
        $this->delete('/portal/teaching/offers/'.A::id('courseOffer'), ['etag' => self::TAG])->assertStatus(303)->assertRedirect(url('/portal/classes'));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/teachingOffers/'.A::id('courseOffer')));

        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Offer withdrawn</div>', false);
    }

    public function test_the_forms_first_group_offers_what_the_person_teaches_and_applies_for_the_rest(): void
    {
        $this->signInTeaching();
        $this->scriptForm(
            [[...self::course('laser', 'Laser cutting'), 'needsMoreInstructors' => true], self::course('lathe', 'Wood lathe', true, self::demand(3)), self::otherCourse('pottery', 'Pottery'), self::otherCourse('alpha', 'Alpha course')],
            [$this->coming('later', 'Laser cutting on Friday', 'laser', '+5 days'), $this->coming('other', 'Pottery for all', 'pottery', '+1 day'), $this->coming('sooner', 'Laser cutting on Monday', 'laser', '+2 days')],
            [$this->offer('classOffer', 'laser', 'later')],
        );

        $form = $this->get('/portal/teaching/applications/new')->assertOk();
        $content = (string) $form->getContent();

        $form->assertSeeInOrder(['<optgroup label="Needs a teacher">', '>Laser cutting<', '>Pottery for all, '.$this->now->modify('+1 day')->format('D j F').'<',
            '>Laser cutting on Monday, '.$this->now->modify('+2 days')->format('D j F').'<', '>Laser cutting on Friday, '.$this->now->modify('+5 days')->format('D j F').' (offered)<',
            '</optgroup>', '<optgroup label="All courses">', '>Alpha course<', '</optgroup>', 'Dates you can teach', 'What you know about it'], false);
        $this->assertStringContainsString('value="offerCourse-'.A::id('laser').'"', $content);
        $this->assertStringContainsString('value="offerClass-'.A::id('sooner').'"', $content);
        $this->assertStringContainsString('value="apply-'.A::id('pottery').'-'.A::id('other').'"', $content);
        $this->assertMatchesRegularExpression('#value="offerClass-'.A::id('later').'"[^>]*\bdisabled#', $content);
        $this->assertStringNotContainsString('Wood lathe', $content, 'A course that does not need more instructors is not in the first group, whatever its demand.');
        $this->assertSame(1, substr_count($content, '>Pottery'), 'Pottery is applied for from its class alone.');
        $this->assertStringContainsString('data-mh-shown-when="pick:offerCourse-'.A::id('laser').'"', $content);
        $events = $this->api->callsTo('GET', '/api/v1/events')[0]['query'];
        $this->assertSame([$this->now->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')], [$events['from'], $events['until']]);
        $this->assertContains($events['needsTeacher'], ['true', true, '1']);
        $this->assertSame('open', $this->api->callsTo('GET', $this->offersPath())[0]['query']['status']);
    }

    public function test_an_offer_for_a_course_sends_the_dates_given_with_what_you_know_and_the_key(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', $this->offersPath(), 201, $this->offer('made', 'laser'));
        $first = $this->now->modify('+10 days')->setTime(18, 0);
        $third = $this->now->modify('+17 days')->setTime(18, 30);

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerCourse-'.A::id('laser'), 'starts' => [0 => $first->format('Y-m-d\TH:i'), 1 => '', 3 => $third->format('Y-m-d\TH:i')], 'note' => ' Evenings suit me. '])
            ->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $call = $this->api->callsTo('POST', $this->offersPath())[0];
        $this->assertSame(['courseId' => A::id('laser'), 'starts' => [$first->format(C::MOMENT), $third->format(C::MOMENT)], 'note' => 'Evenings suit me.'], $call['body']);
        $this->assertSame(str_repeat('o', 32), $call['headers']['Idempotency-Key']);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/instructorApplications'));
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Offer sent</div>', false);
    }

    public function test_with_script_off_add_date_sends_nothing_and_draws_the_dates_typed_and_one_more(): void
    {
        $this->signInTeaching();
        $first = $this->now->modify('+10 days')->setTime(18, 0)->format('Y-m-d\TH:i');

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerCourse-'.A::id('laser'), 'starts' => [$first], 'mhRepeater' => 'add starts'])
            ->assertRedirect(url('/portal/teaching/applications/new'));

        $this->assertSame([], $this->api->callsTo('POST', $this->offersPath()), 'Add sends nothing.');
        $this->scriptForm([[...self::course('laser', 'Laser cutting'), 'needsMoreInstructors' => true]]);
        $form = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/portal/teaching/applications/new')->assertOk()->getContent());
        $this->assertSame(2, substr_count($form, 'type="datetime-local"'), 'The date typed, and one more.');
        $this->assertMatchesRegularExpression('#name="starts\[0\]"\s+value="'.$first.'"#', $form);
        $this->assertMatchesRegularExpression('#value="offerCourse-'.A::id('laser').'"[^>]*\bselected#', $form);
    }

    public function test_an_offer_for_a_class_asks_no_date_and_sends_the_class_with_what_you_know(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', $this->offersPath(), 201, $this->offer('made', 'laser', 'sooner'));

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('c', 32), 'pick' => 'offerClass-'.A::id('sooner'), 'starts' => [''], 'note' => 'I teach it often.'])
            ->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $call = $this->api->callsTo('POST', $this->offersPath())[0];
        $this->assertSame(['eventId' => A::id('sooner'), 'note' => 'I teach it often.'], $call['body']);
        $this->assertSame(str_repeat('c', 32), $call['headers']['Idempotency-Key']);
    }

    public function test_the_first_date_is_required_with_no_call_and_a_refusal_comes_back_on_the_form_with_what_was_typed(): void
    {
        $this->signInTeaching();
        $back = url('/portal/teaching/applications/new');
        $laser = [[...self::course('laser', 'Laser cutting'), 'needsMoreInstructors' => true]];

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerCourse-'.A::id('laser'), 'starts' => ['', ''], 'note' => 'Weekends.'])->assertRedirect($back);
        $this->assertCount(0, $this->api->callsTo('POST', $this->offersPath()));
        $this->scriptForm($laser);
        $this->get('/portal/teaching/applications/new')->assertOk()->assertSeeText('Give a date and a time you can teach.');

        $typed = $this->now->modify('+400 days')->setTime(18, 0)->format('Y-m-d\TH:i');
        $this->api->respond('POST', $this->offersPath(), 400, A::refusal('invalidArgument', 'A date is more than a year ahead.', ['starts.0' => 'Give a date within a year.']));
        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerCourse-'.A::id('laser'), 'starts' => [$typed, ''], 'note' => 'Weekends.'])->assertRedirect($back);
        $this->scriptForm($laser);

        $form = $this->get('/portal/teaching/applications/new')->assertOk();
        $form->assertSeeText('A date is more than a year ahead.')->assertSeeText('Give a date within a year.');
        $form->assertSee('value="'.$typed.'"', false)->assertSee('>Weekends.</textarea>', false);
    }

    public function test_every_control_works_with_script_off(): void
    {
        $this->signInTeaching();
        $this->scriptBoard(
            [self::course('laser', 'Laser cutting'), self::course('weld', 'Welding basics', false)],
            [$this->offer('courseOffer', 'laser')],
        );

        $content = (string) $this->get('/portal/classes')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="withdrawOffer'.A::id('courseOffer').'".*?action="http://localhost/portal/teaching/offers/'.A::id('courseOffer').'" data-mh-target="'.ShowClasses::BOARD.'" >.*?name="_method" value="DELETE"#s', $content);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/teaching/courses/'.A::id('laser').'/instructor" data-mh-target="'.ShowClasses::BOARD.'">.*?name="_method" value="PATCH">\s*<input type="hidden" name="active" value="0">\s*<button type="submit"[^>]*>Pause my teaching</button>#s', $content);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/teaching/courses/'.A::id('weld').'/instructor" data-mh-target="'.ShowClasses::BOARD.'">.*?name="active" value="1">\s*<button type="submit"[^>]*>Resume my teaching</button>#s', $content);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/courses/'.A::id('laser').'/text" data-mh-modal data-mh-target="'.ShowClasses::BOARD.'" data-testid="editTaughtCourse">Edit the course</a>', $content);
    }

    public function test_courses_you_teach_says_teaching_or_paused_and_each_press_calls_for_the_person_and_says_so(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::course('laser', 'Laser cutting'), self::course('weld', 'Welding basics', false)]);

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'coursesYouTeach');
        $this->assertMatchesRegularExpression('#Laser cutting</a>\s*<span class="badge bg-success-lt" data-testid="courseActive">Teaching</span>.*Welding basics</a>\s*<span class="badge bg-secondary-lt" data-testid="courseNotActive">Paused</span>#s', $card);

        $path = '/api/v1/courses/'.A::id('laser').'/instructors/'.$this->personId;
        $this->api->respond('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => false]);
        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'])->assertStatus(303)->assertRedirect(url('/portal/classes'));
        $this->assertSame(['active' => false], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting', false)]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Status saved</div>', false);

        $this->api->respond('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => true]);
        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '1'])->assertStatus(303);
        $this->assertSame(['active' => true], $this->api->callsTo('PATCH', $path)[1]['body']);
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Status saved</div>', false);
    }

    public function test_pause_my_teaching_acts_in_place_redrawing_the_instructors_card_and_saying_so(): void
    {
        $this->signInTeaching();
        $path = '/api/v1/courses/'.A::id('laser').'/instructors/'.$this->personId;
        $this->api->respond('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => false]);

        $this->call('PATCH', '/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'], [], [], InPlace::pressed(ShowClasses::BOARD, url('/portal/classes')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/classes'));
        $this->drawAgain();
        $this->scriptBoard([self::course('laser', 'Laser cutting', false)]);
        $html = (string) $this->get('/portal/classes', InPlace::read(ShowClasses::BOARD))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#Laser cutting</a>\s*<span class="badge bg-secondary-lt" data-testid="courseNotActive">Paused</span>.*?>Resume my teaching</button>#s', InPlace::part($html, 'teachingBoard'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Status saved</div>', $html);
    }

    public function test_a_mark_with_another_value_is_refused_with_no_call_and_a_refusal_of_a_press_is_drawn_over_the_cards(): void
    {
        $this->signInTeaching();
        $path = '/api/v1/courses/'.A::id('laser').'/instructors/'.$this->personId;

        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => 'yes'])->assertRedirect(url('/portal/classes'));
        $this->assertCount(0, $this->api->callsTo('PATCH', $path));
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="pressRefused"', false)->assertSeeText('Choose whether you are teaching or paused.');

        $this->drawAgain();
        $this->api->respond('PATCH', $path, 404, A::refusal('notFound', 'You are not an instructor of this course.'));
        $this->patch('/portal/teaching/courses/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'])->assertRedirect(url('/portal/classes'));
        $this->scriptBoard([self::course('laser', 'Laser cutting')]);
        $page = $this->get('/portal/classes')->assertOk();
        $page->assertSeeInOrder(['data-testid="teachingClasses"', 'data-testid="pressRefused"', 'You are not an instructor of this course.', 'data-testid="coursesYouTeach"'], false);
    }

    public function test_each_read_refused_is_shown_in_its_card(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 503, A::refusal('unavailable', 'Your courses could not be read. Try again in a minute.'));
        $page = $this->get('/portal/classes')->assertOk();
        $this->assertStringContainsString('Your courses could not be read.', self::cardOf($page, 'coursesYouTeach'));

        $this->drawAgain();
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('laser', 'Laser cutting')]));
        $this->api->respond('GET', $this->offersPath(), 503, A::refusal('unavailable', 'Your offers could not be read. Try again in a minute.'));
        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'coursesYouTeach');
        $this->assertStringContainsString('Your offers could not be read.', $card);
        $this->assertStringContainsString('Laser cutting', $card);
    }
}
