<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CourseAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * The visitor's Classes page and a course's page for a visitor (docs/design.md POR-8, EVT-17, EVT-41): the
 * page reads listCourses and listEvents as a visitor in one round, every page of each; it groups the courses
 * by category A to Z, a course under every category it names and "Other classes" last, each a card with its
 * picture, its next class with the seats where few are left, and both prices, a course for members marked
 * Members with its member's price for members; the courses that need instructors and have no class coming stand in
 * the fold at the end with Interested in teaching, each card a link to the course's own page. A course's
 * page is a page of its own: its head, its coming classes each with Register beside the prices, Request a
 * date with Sign in to ask, its picture, its facts and its description, and a course for members draws so too,
 * offering Sign in on its classes and no visitor's price. A person signed in is sent on to their own pages; the
 * public menu offers Classes after Home.
 */
final class ClassesTest extends PortalTestCase
{
    /**
     * A moment some days on, at an hour, in the organization's time zone, which these tests keep as UTC.
     *
     * @param  int  $days  How many days after today.
     * @param  int  $hour  The hour.
     */
    private static function at(int $days, int $hour = 18): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+'.$days.' days')->setTime($hour, 0);
    }

    /**
     * A course as listCourses answers it to a visitor, whole.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function course(string $word, string $name, array $fields = []): array
    {
        return CourseAnswers::course($word, ['name' => $name, 'pricingLevels' => PricingLevelAnswers::one(C::money(2500), C::money(4000), null), ...$fields]);
    }

    /**
     * The next class a course names.
     *
     * @param  string  $word  The word the class's id is made from.
     * @param  \DateTimeImmutable  $starts  When it starts.
     * @return array<string, string>
     */
    private static function next(string $word, \DateTimeImmutable $starts): array
    {
        return ['id' => A::id($word), 'etag' => '"r6644c9a55dd376ee2f01a9c1bcda90c1"', 'title' => 'A class', 'startsAt' => $starts->format(C::MOMENT)];
    }

    public function test_the_courses_stand_in_their_groups_a_to_z_with_other_classes_last_and_the_fold_of_those_looking_for_an_instructor(): void
    {
        $wood = C::category('wood', 'Woodshop');
        $laser = C::category('laser', 'Laser');
        $this->api->respond('GET', '/api/v1/courses', 200, A::list([
            self::course('lathe', 'Wood lathe', ['categories' => [$wood], 'picture' => CourseAnswers::picture('lathePic', 'lathe'), 'description' => "Turning **between** centers.\n\nBring glasses.", 'descriptionText' => "Turning between centers.\nBring glasses.",
                'nextClass' => self::next('latheClass', self::at(3))]),
            self::course('engrave', 'Engraving', ['categories' => [$laser, $wood]]),
        ], 'nextPage'));
        $this->api->respond('GET', '/api/v1/courses', 200, A::list([
            self::course('cnc', 'Router sign-off', ['categories' => [$wood], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'nextClass' => self::next('cncClass', self::at(5))]),
            self::course('solder', 'Soldering'),
            self::course('tig', 'TIG welding', ['categories' => [$laser], 'needsMoreInstructors' => true]),
        ]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([
            C::event('latheClass', 'Wood lathe class', self::at(3), ['seats' => ['limit' => 6, 'left' => 2, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]),
        ]));

        $page = $this->get('/classes');

        $page->assertOk();
        $page->assertSeeInOrder(['5 classes', 'Laser', '1 class', 'Engraving', 'Woodshop', '3 classes', 'Wood lathe', 'Turning between centers.', 'Next:', '2 seats left', '$40', 'Members $25',
            'Engraving', 'No dates scheduled', 'Request one', 'Members', 'Router sign-off', 'Next:', '$25', 'For members',
            'Other classes', 'Soldering', 'Courses looking for an instructor (1)', 'Interested in teaching', 'TIG welding']);
        $html = (string) $page->getContent();
        $this->assertSame(5, substr_count($html, 'data-testid="courseTile"'), 'A course stands under every category it names, and the fold\'s in none.');
        $this->assertStringContainsString('src="/courses/'.A::id('lathe').'/pictures/'.A::id('lathePic').'"', $html);
        $this->assertStringContainsString('href="'.url('/courses/'.A::id('lathe')).'" data-testid="courseTile" data-mh-page>', $html);
        $this->assertStringContainsString('href="'.url('/courses/'.A::id('cnc')).'" data-testid="courseTile" data-mh-page>', $html, 'A course for members opens its own page too.');
        $this->assertStringContainsString('href="http://localhost/signIn?returnTo=%2Fportal%2Fteaching%2Fapplications%2Fnew"', $html);
        $this->assertStringContainsString('<details class="card mh-classes__fold" data-testid="classesFold">', $html, 'The fold opens with script off.');
        $this->assertStringContainsString('href="http://localhost/classes?group='.A::id('laser').'" data-mh-target="publicClasses"', $html);

        $this->assertSame([['limit' => '200'], ['cursor' => 'nextPage', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/courses'), 'query'), 'Every page is read, with no filter.');
        $this->assertSame(['state' => 'published', 'audience' => 'everyone', 'type' => 'class', 'coming' => 'true', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/events')[0]['query']);
    }

    public function test_a_chip_keeps_its_group_alone_and_coming_up_says_where_a_group_has_nothing_coming(): void
    {
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([
            self::course('lathe', 'Wood lathe', ['categories' => [C::category('wood', 'Woodshop')], 'nextClass' => self::next('latheClass', self::at(3))]),
            self::course('engrave', 'Engraving', ['categories' => [C::category('laser', 'Laser')]]),
        ]));
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([]));

        $chosen = (string) $this->get('/classes?group='.A::id('laser'))->assertOk()->getContent();
        $coming = (string) $this->get('/classes?view=coming&group='.A::id('laser'))->assertOk()->getContent();

        $this->assertStringContainsString('Engraving', $chosen);
        $this->assertStringNotContainsString('Wood lathe', $chosen);
        $this->assertMatchesRegularExpression('#aria-current="true"\s*>Laser</a>#', $chosen);
        $this->assertStringContainsString('No classes of Laser coming up.', $coming);
    }

    public function test_a_course_page_draws_its_picture_facts_coming_classes_with_register_and_the_way_to_ask(): void
    {
        $this->api->respond('GET', '/api/v1/courses/'.A::id('lathe'), 200, self::course('lathe', 'Wood lathe', [
            'categories' => [C::category('wood', 'Woodshop')], 'picture' => CourseAnswers::picture('lathePic', 'lathe'), 'description' => "Turning between centers.\nBring glasses.",
        ]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([
            C::event('latheClass', 'Wood lathe class', self::at(4), ['seats' => ['limit' => 6, 'left' => 0, 'status' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]),
        ]));

        $page = $this->get('/courses/'.A::id('lathe'));

        $page->assertOk();
        $page->assertSeeInOrder(['All classes', 'Wood lathe', 'Woodshop', 'Coming classes', 'Pick a day and register', '$40', 'Members $25', 'Full', 'Register', 'Request a date', 'Sign in to ask',
            'Price', '$40', 'Member price', '$25', 'Turning between centers.', 'Bring glasses.']);
        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'The course\'s page is a page of its own.');
        $this->assertStringContainsString('class="btn btn-outline-primary w-100" data-testid="publicCourseSignIn"', $html, 'While a class is coming, Register is the page\'s act.');
        $this->assertStringContainsString('src="/courses/'.A::id('lathe').'/pictures/'.A::id('lathePic').'"', $html);
        $this->assertStringContainsString('href="http://localhost/events/'.A::id('latheClass').'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="returnTo" value="/portal/classes/'.A::id('lathe').'">', $html);
        $this->assertSame(['state' => 'published', 'courseId' => A::id('lathe'), 'coming' => 'true', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/events')[0]['query'], 'No filter by type, which would leave a class for members out.');
    }

    public function test_a_course_page_for_members_draws_the_members_mark_the_members_price_and_sign_in_on_its_class(): void
    {
        $this->api->respond('GET', '/api/v1/courses/'.A::id('cnc'), 200, self::course('cnc', 'Router sign-off', [
            'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'description' => 'Cutting sheet goods.', 'nextClass' => self::next('cncClass', self::at(5)),
        ]));
        // A visitor is listed a class for members short, with its course.
        $short = static fn (string $word, int $days): array => [
            ...array_intersect_key(C::event($word, 'Router sign-off', self::at($days)), array_flip(['id', 'etag', 'title', 'startsAt', 'endsAt', 'startsOn'])),
            'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'whole' => false, 'over' => false, 'course' => ['id' => A::id('cnc'), 'etag' => '"r6644c9a55dd376ee2f01a9c1bcda90c1"', 'name' => 'Router sign-off'],
        ];
        $this->api->respond('GET', '/api/v1/events', 200, A::list([$short('cncClass', 5), $short('cncLater', 12)]));

        $page = $this->get('/courses/'.A::id('cnc'));

        $page->assertOk();
        $page->assertSeeInOrder(['Router sign-off', 'Members', 'Coming classes', '$25', 'For members', 'Sign in', 'Request a date', 'Member price', '$25', 'Cutting sheet goods.']);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('href="http://localhost/signIn?returnTo=%2Fevents%2F'.A::id('cncClass').'" data-mh-page data-testid="publicCourseClassSignIn"', $html, 'Sign in comes back to the class\'s page.');
        $this->assertSame(2, substr_count($html, 'data-testid="publicCourseClassSignIn"'), 'Every coming class of it is listed.');
        $this->assertStringNotContainsString('data-testid="publicCourseRegister"', $html);
        $this->assertStringNotContainsString('$40', $html, 'No visitor pays the visitor\'s price of a course for members.');
    }

    public function test_a_course_page_draws_its_description_as_a_documents_text_and_typed_markup_as_text(): void
    {
        $this->api->respond('GET', '/api/v1/courses/'.A::id('lathe'), 200, self::course('lathe', 'Wood lathe', [
            'description' => "# Before you come\n\n- Bring **glasses**.\n- Wear <b>boots</b>.\n\n<script>alert(1)</script>",
        ]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/courses/'.A::id('lathe'));

        $page->assertOk();
        $html = (string) $page->getContent();
        $text = substr($html, (int) strpos($html, 'data-testid="publicCourseText"'));
        $this->assertMatchesRegularExpression('#<h3 class="mt-3">Before you come</h3>#', $text, 'A heading is drawn as one.');
        $this->assertMatchesRegularExpression('#<ul>\s*<li>Bring <strong>glasses</strong>.</li>#', $text, 'A list is drawn as one.');
        $this->assertStringContainsString('Wear &lt;b&gt;boots&lt;/b&gt;.', $text, 'Markup typed shows as the text it is.');
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $text);
        $this->assertStringNotContainsString('<script>alert', $html);
    }

    public function test_with_no_course_the_page_says_there_are_none(): void
    {
        $this->api->respond('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/classes');

        $page->assertOk()->assertSee('No classes to show')->assertDontSee('data-testid="courseTile"', false);
    }

    public function test_a_person_signed_in_is_sent_on_to_their_own_classes_page(): void
    {
        $this->signInAsMember();

        $this->get('/classes')->assertStatus(303)->assertRedirect('http://localhost/portal/classes');
        $this->get('/courses/'.A::id('lathe'))->assertStatus(303)->assertRedirect('/portal/classes/'.A::id('lathe'));

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses'));
    }

    public function test_the_public_menu_offers_classes_after_home_and_marks_it_on_its_page(): void
    {
        $this->api->respond('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));

        $html = (string) $this->get('/classes')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Home</span></a>\s*<a class="nav-link" href="http://localhost/classes"\s+aria-current="page"\s*><span class="nav-link-title">Classes</span></a>\s*<a class="nav-link" href="http://localhost/join"#', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
    }
}
