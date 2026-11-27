<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Support\Portal\CourseCard;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The visitor's Classes page (docs/design.md POR-8): read from listEvents as a visitor reads it, asking only
 * the published classes for everyone still to come and following every page; a card for each course, the
 * course of the soonest class first, with its first category, its name, who can come, both prices and each
 * class's day and seats, each day opening the class's page over this one; "No classes to show" with none,
 * and nothing about teaching. A person signed in is sent on to their own Classes page; the public menu
 * offers Classes after Home.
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
     * A class of a course, as listEvents answers it to a visitor.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $course  The word its course's id is made from.
     * @param  string  $name  Its course's name.
     * @param  \DateTimeImmutable  $starts  When it starts.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function classOf(string $word, string $course, string $name, \DateTimeImmutable $starts, array $fields = []): array
    {
        return C::event($word, $name.' class', $starts, ['course' => ['id' => A::id($course), 'etag' => '"ra0ec854759d61788ed30f63c514af78b"', 'name' => $name]] + $fields);
    }

    public function test_a_visitor_sees_a_card_for_each_course_the_soonest_first_with_its_classes_read_whole_as_a_visitor(): void
    {
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::classOf('laserOne', 'laser', 'Laser cutter intro', self::at(2), [
                'etag' => '"r4ba5ee8ec780dd04a43fcd8ea3ac70dc"',
                'categories' => [C::category('laserCategory', 'Laser'), C::category('other', 'Another category')],
                'pricingLevels' => PricingLevelAnswers::one(C::money(2500), C::money(3500), null),
                'asks' => [['type' => 'age', 'words' => 'Ages 16 and up'], ['type' => 'agreements', 'words' => 'You sign the liability waiver first.']],
                'seats' => ['limit' => 6, 'left' => 3, 'standing' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            ]),
            self::classOf('sawOne', 'saw', 'Table saw basics', self::at(3), ['categories' => [C::category('woodCategory', 'Woodworking')]]),
        ], 'nextPage'));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::classOf('laserTwo', 'laser', 'Laser cutter intro', self::at(9), [
                'seats' => ['limit' => 6, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            ]),
        ]));

        $page = $this->get('/classes');

        $page->assertOk();
        $page->assertSee('<title>Classes · ', false);
        $page->assertSeeInOrder(['Laser', 'Laser cutter intro', 'Ages 16 and up', '$35', 'members $25',
            self::at(2)->format(CourseCard::DAY), '3 seats left', self::at(9)->format(CourseCard::DAY), 'Full',
            'Woodworking', 'Table saw basics', '$35', 'members $20', self::at(3)->format(CourseCard::DAY), '8 seats left']);
        $html = (string) $page->getContent();
        $this->assertSame(2, substr_count($html, 'data-testid="publicCourse"'), 'One card for each course.');
        $this->assertSame(3, substr_count($html, 'data-testid="publicClass"'));
        $this->assertStringContainsString('href="'.url('/events/'.A::id('laserTwo')).'" data-mh-modal data-mh-target="publicClasses"', $html);
        foreach (['You sign the liability waiver first.', 'Another category', 'Teaching', 'I\'m interested!', 'Suggest a class', 'No classes to show'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $page->assertSee('href="http://localhost/signIn?returnTo=%2Fportal%2Fclasses"', false);

        $calls = $this->api->callsTo('GET', '/api/v1/events');
        $this->assertCount(2, $calls, 'Every page is read.');
        $this->assertSame(['state' => 'published', 'audience' => 'everyone', 'type' => 'class', 'coming' => 'true', 'limit' => '200'], $calls[0]['query'], 'Only the published classes for everyone still to come, over no span: never a class for members.');
        $this->assertSame('nextPage', $calls[1]['query']['cursor']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses'), 'No course is read.');
    }

    public function test_with_no_class_coming_the_page_says_there_are_none(): void
    {
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/classes');

        $page->assertOk()->assertSee('No classes to show')->assertDontSee('data-testid="publicCourse"', false);
    }

    public function test_a_person_signed_in_is_sent_on_to_their_own_classes_page(): void
    {
        $this->signInAsMember();

        $this->get('/classes')->assertStatus(303)->assertRedirect('http://localhost/portal/classes');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events'));
    }

    public function test_the_public_menu_offers_classes_after_home_and_marks_it_on_its_page(): void
    {
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));

        $html = (string) $this->get('/classes')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Home</span></a>\s*<a class="nav-link" href="http://localhost/classes"\s+aria-current="page"\s*><span class="nav-link-title">Classes</span></a>\s*<a class="nav-link" href="http://localhost/join"#', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
    }
}
