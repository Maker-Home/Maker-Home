<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * Teaching for every person signed in (docs/design.md EVT-41, POR-12), with the client faked: the page for
 * a person who teaches nothing, in order and with no Classes card; the organization's words about teaching
 * with their line breaks, and not drawn while it wrote none; each state of a course's row, with no button
 * to apply; the one button in the head; the empty card; Your applications with Withdraw; Interested in
 * teaching a course with its dropdown in its two groups, none repeated, its call's body and key, an empty field refused with no
 * call, a refusal kept and script off; the teacher's page with the card at its foot and no words about
 * teaching; a person who can apply for no course, with the dropdown disabled; and each read refused in its
 * card.
 */
final class TeachingForMembersTest extends PortalTestCase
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
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([]));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
    }

    /**
     * Sign a person in.
     *
     * @param  bool  $teaching  Whether they teach a class that counts now.
     * @param  ?string  $aboutTeaching  The organization's words about teaching; null for none.
     */
    private function signIn(bool $teaching = false, ?string $aboutTeaching = null): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, ['aboutTeaching' => $aboutTeaching] + A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * A course as listCourses answers it to the person.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $yours  What of it is the person's, beyond nothing.
     * @param  array<string, mixed>  $fields  Its other fields.
     * @return array<string, mixed>
     */
    private static function course(string $word, string $name, array $yours = [], array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r8505fc4305990e84005fb4d4e18144db"', 'name' => $name, 'description' => "Learn the basics.\n\nBring closed shoes.\n", 'descriptionText' => "Learn the basics.\nBring closed shoes.", 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'classReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => true,
            'yours' => [...['classRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => true], ...$yours], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
            ...$fields,
        ];
    }

    /**
     * An open application to teach, as the operations of instructor applications give one.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $courseWord  Its course's word.
     * @param  string  $courseName  Its course's name.
     * @return array<string, mixed>
     */
    private function application(string $word, string $courseWord, string $courseName): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r8505fc4305990e84005fb4d4e18144db"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'course' => ['id' => A::id($courseWord), 'etag' => '"r97a8cdfdd779d9caadbc58e928407c6e"', 'name' => $courseName],
            'note' => 'I build furniture at home.', 'status' => 'open',
            'createdAt' => $this->now->modify('-2 days')->format(C::MOMENT), 'endedAt' => null,
        ];
    }

    /**
     * The person's instructor applications.
     */
    private function applicationsPath(): string
    {
        return '/api/v1/people/'.$this->personId.'/instructorApplications';
    }

    /**
     * Script the page's reads for a person on no course's list: no class taught, then the courses that
     * need teachers and the open applications.
     *
     * @param  list<array<string, mixed>>  $needed  The courses that need more instructors.
     * @param  list<array<string, mixed>>  $applications  Their open applications.
     */
    private function scriptPage(array $needed, array $applications = []): void
    {
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 200, A::list($needed));
        $this->api->respond('GET', $this->applicationsPath(), 200, A::list($applications));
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

    public function test_a_member_who_teaches_nothing_sees_about_teaching_the_courses_and_their_applications_in_order_and_no_classes(): void
    {
        $this->signIn(aboutTeaching: "Share what you know.\nInstructors are paid for each class.\n");
        $this->scriptPage([self::course('wood', 'Woodshop basics', [], ['categories' => [['id' => A::id('cat'), 'etag' => '"r0af776dbd07d42d9bb33861319515699"', 'name' => 'Woodworking']]])], [$this->application('mine', 'laser', 'Laser cutting')]);

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeInOrder(['data-testid="classRequests"', 'data-testid="instructorApplications"', 'id="classCourses"', 'data-testid="teachingHeading">Teaching</h2>', 'data-testid="aboutTeaching"', 'data-testid="coursesNeedTeachers"'], false);
        $page->assertDontSee('data-testid="teachingClasses"', false)->assertDontSee('data-testid="practiceClass"', false)->assertDontSee('data-testid="needTeacher"', false);
        $this->assertStringContainsString('Share what you know.<br> Instructors are paid for each class.', self::cardOf($page, 'aboutTeaching'));
        $card = self::cardOf($page, 'coursesNeedTeachers');
        $this->assertMatchesRegularExpression('#>Woodworking</span>\s*<span class="fw-bold" data-testid="courseNeedsTeachersName">Woodshop basics</span>\s*<span class="text-secondary" data-testid="courseNeedsTeachersStart">Learn the basics.</span>#', $card);
        $needed = $this->api->callsTo('GET', self::COURSES)[1]['query'];
        $this->assertContains($needed['needsMoreInstructors'], ['true', true, '1']);
        $this->assertSame('100', (string) $needed['limit']);
        $applications = $this->api->callsTo('GET', $this->applicationsPath())[0]['query'];
        $this->assertSame(['open', '100'], [$applications['status'], (string) $applications['limit']]);
    }

    public function test_about_teaching_is_not_drawn_while_the_organization_wrote_none(): void
    {
        $this->signIn();
        $this->scriptPage([self::course('wood', 'Woodshop basics')]);

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertDontSee('data-testid="aboutTeaching"', false)->assertSee('data-testid="coursesNeedTeachers"', false)->assertDontSee('data-testid="instructorApplications"', false);
    }

    public function test_each_course_is_drawn_as_its_state_calls_for_with_one_button_to_apply_in_the_head(): void
    {
        $this->signIn();
        $this->scriptPage([
            self::course('applied', 'Applied course', ['instructorApplication' => $this->application('open', 'applied', 'Applied course'), 'mayApply' => false]),
            self::course('active', 'Active course', ['instructor' => ['active' => true], 'mayApply' => false]),
            self::course('resting', 'Resting course', ['instructor' => ['active' => false], 'mayApply' => false]),
            self::course('open', 'Open course'),
            self::course('closed', 'Closed course', ['mayApply' => false]),
        ]);

        $page = $this->get('/portal/classes')->assertOk();
        $card = self::cardOf($page, 'coursesNeedTeachers');

        $this->assertStringNotContainsString('Active course', $card);
        $this->assertSame(4, substr_count($card, 'data-testid="courseNeedsTeachers"'));
        $rows = explode('data-testid="courseNeedsTeachers"', $card);
        $this->assertStringContainsString('data-testid="applicationWaiting">Waiting for an answer</span>', $rows[1]);
        $this->assertStringNotContainsString('<button', $rows[1]);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/teaching/courses/'.A::id('resting').'/instructor" data-mh-target="'.ShowClasses::BOARD.'">.*?name="_method" value="PATCH">\s*<input type="hidden" name="active" value="1">\s*<button type="submit"[^>]*>Resume my teaching</button>#s', $rows[2]);
        $this->assertStringNotContainsString('<button', $rows[3].$rows[4]);
        $this->assertStringNotContainsString('/portal/teaching/applications/new', $card);
        $page->assertSee('<a class="btn btn-primary" href="http://localhost/portal/teaching/applications/new" data-mh-modal data-mh-target="'.ShowClasses::BOARD.'" data-testid="interestedInTeaching">Interested in teaching a course</a>', false);
    }

    public function test_with_no_course_needing_teachers_the_card_says_so(): void
    {
        $this->signIn();
        $this->scriptPage([]);

        $this->assertStringContainsString('No courses need teachers now', self::cardOf($this->get('/portal/classes')->assertOk(), 'coursesNeedTeachers'));
    }

    public function test_your_applications_lists_each_open_one_and_withdraw_withdraws_it(): void
    {
        $this->signIn();
        $this->scriptPage([], [$this->application('mine', 'laser', 'Laser cutting')]);

        $card = self::cardOf($this->get('/portal/classes')->assertOk(), 'instructorApplications');

        $this->assertMatchesRegularExpression('#Laser cutting</td>\s*<td[^>]*>I build furniture at home.</td>\s*<td[^>]*>'.preg_quote($this->now->modify('-2 days')->format('D j F'), '#').'</td>#', $card);
        $this->assertStringContainsString('Withdraw your application?', $card);
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="withdrawApplication0".*?action="http://localhost/portal/teaching/applications/'.A::id('mine').'" data-mh-target="'.ShowClasses::BOARD.'"\s*>.*?name="_method" value="DELETE"#s', $card);

        $this->api->respond('DELETE', '/api/v1/instructorApplications/'.A::id('mine'), 200, ['etag' => '"r5ea500f109929702cfff4322a9b998c0"', ...$this->application('mine', 'laser', 'Laser cutting'), 'status' => 'withdrawn', 'endedAt' => $this->now->format(C::MOMENT)]);
        $this->delete('/portal/teaching/applications/'.A::id('mine'), ['etag' => self::TAG])->assertStatus(303)->assertRedirect(url('/portal/classes'));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/instructorApplications/'.A::id('mine')));
        $this->api->forgetResponses();
        $this->asANewRequest();
        $this->signIn();
        $this->scriptPage([]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Application withdrawn</div>', false)->assertDontSee('data-testid="instructorApplications"', false);
    }

    public function test_withdraw_goes_with_the_applications_tag_and_a_change_since_is_drawn_with_the_row_keeping_the_tag_it_sent(): void
    {
        $drawn = '"r00000000000000000000000000000001"';
        $tagOf = static fn (string $card): string => preg_match('#action="http://localhost/portal/teaching/applications/'.A::id('mine').'".*?name="etag" value="([^"]*)"#s', $card, $found) === 1 ? html_entity_decode($found[1]) : '';
        $this->signIn();
        $this->scriptPage([], [[...$this->application('mine', 'laser', 'Laser cutting'), 'etag' => $drawn]]);
        $first = self::cardOf($this->get('/portal/classes')->assertOk(), 'instructorApplications');
        $this->api->respond('DELETE', '/api/v1/instructorApplications/'.A::id('mine'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->delete('/portal/teaching/applications/'.A::id('mine'), ['etag' => $drawn, WithdrawInstructorApplication::APPLICATION => A::id('mine')])->assertRedirect(url('/portal/classes'));
        $sent = $this->api->callsTo('DELETE', '/api/v1/instructorApplications/'.A::id('mine'))[0]['headers']['If-Match'] ?? null;
        $this->api->forgetResponses();
        $this->signIn();
        $this->scriptPage([], [[...$this->application('mine', 'laser', 'Laser cutting'), 'etag' => '"r0000000000000000000000000000beef"']]);
        $page = $this->get('/portal/classes')->assertOk();

        $this->assertSame($drawn, $tagOf($first));
        $this->assertSame($drawn, $sent);
        $page->assertSee('Someone changed this since you opened it. Open it again and make your change there.');
        $this->assertSame($drawn, $tagOf(self::cardOf($page, 'instructorApplications')), 'The refused row keeps the tag it sent.');
    }

    public function test_the_dropdown_lists_the_classes_that_need_a_teacher_first_then_all_other_courses_each_by_name_and_once(): void
    {
        $this->signIn();
        $class = C::event('betaNight', 'Beta night', $this->now->modify('+2 days')->setTime(18, 0), ['course' => ['id' => A::id('beta'), 'etag' => '"r720f057087c5599ade5e7f179d64c706"', 'name' => 'Beta course'], 'instructors' => []]);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([$class]));
        $this->api->respond('GET', self::COURSES, 200, A::list([
            self::course('zebra', 'Zebra course'),
            self::course('wood', 'woodshop extra', [], ['needsMoreInstructors' => false]),
            self::course('taught', 'Taught course', ['instructor' => ['active' => false], 'mayApply' => false], ['needsMoreInstructors' => false]),
            self::course('applied', 'Applied course', ['instructorApplication' => $this->application('open', 'applied', 'Applied course'), 'mayApply' => false], ['needsMoreInstructors' => false]),
            self::course('alpha', 'Alpha extra', [], ['needsMoreInstructors' => false]),
            self::course('closed', 'Closed extra', ['mayApply' => false], ['needsMoreInstructors' => false]),
        ], A::id('next')));
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('beta', 'Beta course', [], ['needsMoreInstructors' => false])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/teachingOffers', 200, A::list([]));

        $form = $this->get('/portal/teaching/applications/new?courseId='.A::id('alpha'))->assertOk();

        $this->assertSame(A::id('next'), $this->api->callsTo('GET', self::COURSES)[1]['query']['cursor'] ?? null);
        $form->assertSeeInOrder(['Interested in teaching a course', '<optgroup label="Needs a teacher">', 'Zebra course', 'Beta night, '.$this->now->modify('+2 days')->format('D j F'),
            '</optgroup>', '<optgroup label="All courses">', 'Alpha extra', 'Applied course (applied)', 'Closed extra', 'woodshop extra', '</optgroup>', 'What you know about it', 'Send'], false);
        $content = (string) $form->getContent();
        foreach (['Applied course', 'Alpha extra', 'Closed extra', 'woodshop extra', 'Zebra course'] as $name) {
            $this->assertSame(1, substr_count($content, '>'.$name), $name.' is listed once.');
        }
        $form->assertDontSee('Taught course')->assertDontSee('>Beta course', false)->assertDontSee('id="applyToTeach-pick-hint"', false)->assertDontSee('Dates you can teach');
        $this->assertStringContainsString('value="apply-'.A::id('beta').'-'.A::id('betaNight').'"', $content);
        $this->assertMatchesRegularExpression('#value="apply-'.A::id('applied').'"[^>]*\bdisabled[^>]*>#', $content);
        $this->assertMatchesRegularExpression('#value="apply-'.A::id('closed').'"[^>]*\bdisabled[^>]*>#', $content);
        $this->assertMatchesRegularExpression('#value="apply-'.A::id('alpha').'"[^>]*\bselected[^>]*>Alpha extra#', $content);
        $this->assertMatchesRegularExpression('#value="apply-'.A::id('wood').'"\s*>woodshop extra#', $content);
    }

    public function test_where_no_course_can_be_chosen_the_dropdown_is_disabled_and_says_so(): void
    {
        $this->signIn();
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('wood', 'Woodshop basics', ['mayApply' => false])]));

        $form = $this->get('/portal/teaching/applications/new')->assertOk();

        $this->assertMatchesRegularExpression('#<select[^>]*required\s+disabled#s', (string) $form->getContent());
        $form->assertSee('id="applyToTeach-pick-hint">'.e("You can't apply to teach any course now.").'</div>', false);
    }

    public function test_interested_in_teaching_sends_the_course_and_what_you_know_with_the_key_working_with_script_off(): void
    {
        $this->signIn();
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('wood', 'Woodshop basics')]));

        $form = $this->get('/portal/teaching/applications/new')->assertOk();

        $content = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#<form[^>]*method="post" action="http://localhost/portal/teaching/applications"#', $content);
        $this->assertMatchesRegularExpression('#<select[^>]*name="pick"[^>]*required#s', $content);
        $this->assertMatchesRegularExpression('#<textarea[^>]*name="note"[^>]*required#s', $content);

        $this->api->respond('POST', $this->applicationsPath(), 201, $this->application('made', 'wood', 'Woodshop basics'));
        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('a', 32), 'pick' => 'apply-'.A::id('wood'), 'note' => ' I build furniture at home. '])
            ->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $call = $this->api->callsTo('POST', $this->applicationsPath())[0];
        $this->assertSame(['courseId' => A::id('wood'), 'note' => 'I build furniture at home.'], $call['body']);
        $this->assertSame(str_repeat('a', 32), $call['headers']['Idempotency-Key']);
        $this->api->forgetResponses();
        $this->signIn();
        $this->scriptPage([]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done">Application sent</div>', false);
    }

    public function test_an_empty_field_is_refused_with_no_call_and_a_refusal_is_kept_with_the_course_chosen(): void
    {
        $this->signIn();
        $back = url('/portal/teaching/applications/new');

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('a', 32), 'pick' => '', 'note' => 'Chairs.'])->assertRedirect($back);
        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('a', 32), 'pick' => 'apply-'.A::id('wood'), 'note' => '  '])->assertRedirect($back);
        $this->assertCount(0, $this->api->callsTo('POST', $this->applicationsPath()));
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('wood', 'Woodshop basics')]));
        $this->get('/portal/teaching/applications/new')->assertOk()->assertSeeText('Say what you know about it.');

        $this->api->respond('POST', $this->applicationsPath(), 409, A::refusal('alreadyApplied', 'You already applied to teach this course.', ['courseId' => 'Your application is waiting for an answer.']));
        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('a', 32), 'pick' => 'apply-'.A::id('wood'), 'note' => 'Chairs and tables.'])->assertRedirect($back);

        $form = $this->get('/portal/teaching/applications/new')->assertOk();
        $form->assertSeeInOrder(['data-testid="refusal"', 'You already applied to teach this course.', 'Your application is waiting for an answer.'], false);
        $form->assertSee('>Chairs and tables.</textarea>', false);
        $this->assertMatchesRegularExpression('#value="apply-'.A::id('wood').'"[^>]*\bselected[^>]*>Woodshop basics#', (string) $form->getContent());
        $form->assertSee('id="applyToTeach-pick-error">Your application is waiting for an answer.', false);
    }

    public function test_a_teacher_sees_teaching_first_then_the_courses_with_the_courses_that_need_teachers_at_the_foot_and_no_about_teaching(): void
    {
        $this->signIn(true, "Share what you know.\n");
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::practice(CarbonImmutable::now()->modify('-10 minutes'))]));
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('wood', 'Woodshop basics', ['instructor' => ['active' => true], 'mayApply' => false])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/teachingOffers', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 200, A::list([self::course('wood', 'Woodshop basics', ['instructor' => ['active' => true], 'mayApply' => false]), self::course('laser', 'Laser cutting')]));
        $this->api->respond('GET', $this->applicationsPath(), 200, A::list([]));

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeInOrder(['data-testid="yourPay">Your pay</a>', 'data-testid="interestedInTeaching">Interested in teaching a course</a>', 'data-testid="teachingHeading">Teaching</h2>',
            'data-testid="teachingClasses"', 'Classes you teach', 'data-testid="practiceClass"', 'data-testid="coursesYouTeach"',
            'data-testid="coursesHeading">Courses</h2>', 'data-testid="classRequests"', 'data-testid="suggestClass"', 'id="classCourses"', 'data-testid="coursesNeedTeachers"'], false);
        $page->assertDontSee('data-testid="aboutTeaching"', false)->assertDontSeeText('Share what you know.');
        $card = self::cardOf($page, 'coursesNeedTeachers');
        $this->assertStringNotContainsString('Woodshop basics', $card);
        $this->assertStringContainsString('Laser cutting', $card);
    }

    public function test_each_read_refused_is_shown_in_its_card(): void
    {
        $this->signIn();
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 200, A::list([]));
        $this->api->respond('GET', self::COURSES, 503, A::refusal('unavailable', 'The courses could not be read. Try again in a minute.'));
        $this->api->respond('GET', $this->applicationsPath(), 503, A::refusal('unavailable', 'Your applications could not be read. Try again in a minute.'));

        $page = $this->get('/portal/classes')->assertOk();

        $this->assertStringContainsString('The courses could not be read.', self::cardOf($page, 'coursesNeedTeachers'));
        $this->assertStringContainsString('Your applications could not be read.', self::cardOf($page, 'instructorApplications'));
    }
}
