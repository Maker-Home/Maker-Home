<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ClassReviewAnswers as R;
use Tests\Support\CourseAnswers;

/**
 * The card Reviews on a course's page in the portal (docs/design.md EVT-47), with the client faked: an
 * instructor of the course reads its figures, each scale question's mean out of 5 and each Yes or No
 * question's share of Yes with how many answered, then each class newest first with how many were asked
 * and answered, a class under the minimum saying so without its answers and one at it listing its figures
 * and its words, with no names, and each class's pictures marked waiting for approval or on the website, apart
 * from the words, whatever its count of answers; a person who does not teach the course is not given the summary and asks
 * for none.
 */
final class CourseReviewsTest extends PortalTestCase
{
    /** The course at the API. */
    private const string API_COURSE = '/api/v1/courses/laserCoursexxxxxxxxxxx';

    public function test_an_instructor_reads_the_figures_and_a_class_under_the_minimum_without_its_answers(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_COURSE, 200, CourseAnswers::course('laserCourse', ['name' => 'Laser basics', 'yours' => self::yours(['active' => true])]));
        $this->api->respond('GET', self::API_COURSE.'/classReviewSummary', 200, R::summary());

        $page = $this->get('/portal/classes/'.A::id('laserCourse'))->assertOk();

        $page->assertSeeTextInOrder(['Reviews', 'Overall, how was the class?', '4.3 out of 5', '4 answers', 'Would you recommend this class to a friend?', '75% Yes', '4 answers',
            'Laser basics, Thursday, January 10', 'Asked 5 · Answered 2', 'Fewer than 3 reviews, so its answers are not shown',
            'Laser basics, Saturday, November 10', 'Asked 6 · Answered 4', '4.3 out of 5', 'What would you change, or what stood out?', 'More time on the cutter.', 'Great class.']);
        $html = (string) $page->getContent();
        $newer = substr($html, (int) strpos($html, 'Asked 5'), (int) strpos($html, 'Asked 6') - (int) strpos($html, 'Asked 5'));
        $this->assertStringNotContainsString('out of 5', $newer, 'A class under the minimum shows no figures.');
        $this->assertSame(2, substr_count($newer, 'data-testid="courseReviewPicture"'), 'A class under the minimum shows its pictures all the same.');
        $this->assertStringContainsString('src="/photos/classReviewPictures/'.A::id('waitingPicture').'"', $newer);
        $this->assertStringContainsString('data-testid="courseReviewPictureMark">Waiting for approval</span>', $newer);
        $this->assertStringContainsString('data-testid="courseReviewPictureMark">On the website</span>', $newer);
    }

    public function test_a_person_who_does_not_teach_the_course_asks_for_no_summary_and_sees_no_card(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_COURSE, 200, CourseAnswers::course('laserCourse', ['name' => 'Laser basics', 'yours' => self::yours(null)]));

        $this->get('/portal/classes/'.A::id('laserCourse'))->assertOk()->assertDontSee('data-testid="courseReviews"', false);

        $this->assertSame([], $this->api->callsTo('GET', self::API_COURSE.'/classReviewSummary'));
    }

    /**
     * What a course says to the person reading it.
     *
     * @param  ?array<string, mixed>  $instructor  Their standing as its instructor; null where they are none.
     * @return array<string, mixed>
     */
    private static function yours(?array $instructor): array
    {
        return ['classRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => $instructor, 'instructorApplication' => null, 'mayApply' => false];
    }
}
