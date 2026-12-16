<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ProgramAnswers;
use Tests\Support\SessionReviewAnswers as R;

/**
 * The card Reviews on a program's page in the portal (docs/design.md EVT-47), with the client faked: an
 * instructor of the program reads its figures, each scale question's mean out of 5 and each Yes or No
 * question's share of Yes with how many answered, then each class newest first with how many were asked
 * and answered, a class under the minimum saying so without its answers and one at it listing its figures
 * and its words, with no names, and each class's pictures marked waiting for approval or on the website, apart
 * from the words, whatever its count of answers; a person who does not teach the program is not given the summary and asks
 * for none.
 */
final class ProgramReviewsTest extends PortalTestCase
{
    /** The program at the API. */
    private const string API_PROGRAM = '/api/v1/programs/las618f4';

    public function test_an_instructor_reads_the_figures_and_a_class_under_the_minimum_without_its_answers(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_PROGRAM, 200, ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'yours' => self::yours(['active' => true])]));
        $this->api->respond('GET', self::API_PROGRAM.'/sessionReviewSummary', 200, R::summary());

        $page = $this->get('/programs/'.A::id('laserProgram').'/laser-basics')->assertOk();

        $page->assertSeeTextInOrder(['Reviews', 'Overall, how was the class?', '4.3 out of 5', '4 answers', 'Would you recommend this class to a friend?', '75% Yes', '4 answers',
            'Laser basics, Thursday, January 10', 'Asked 5 · Answered 2', 'Fewer than 3 reviews, so its answers are not shown',
            'Laser basics, Saturday, November 10', 'Asked 6 · Answered 4', '4.3 out of 5', 'What would you change, or what stood out?', 'More time on the cutter.', 'Great class.']);
        $html = (string) $page->getContent();
        $newer = substr($html, (int) strpos($html, 'Asked 5'), (int) strpos($html, 'Asked 6') - (int) strpos($html, 'Asked 5'));
        $this->assertStringNotContainsString('out of 5', $newer, 'A class under the minimum shows no figures.');
        $this->assertSame(2, substr_count($newer, 'data-testid="programReviewPicture"'), 'A class under the minimum shows its pictures all the same.');
        $this->assertStringContainsString('src="/photos/sessionReviewPictures/'.A::id('waitingPicture').'"', $newer);
        $this->assertStringContainsString('data-testid="programReviewPictureMark">Waiting for approval</span>', $newer);
        $this->assertStringContainsString('data-testid="programReviewPictureMark">On the website</span>', $newer);
    }

    public function test_a_program_with_no_review_yet_says_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_PROGRAM, 200, ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'yours' => self::yours(['active' => true])]));
        $this->api->respond('GET', self::API_PROGRAM.'/sessionReviewSummary', 200, ['etag' => '"r1e35f04dc46809b5543513522f7f3b5e"', ...R::summary(), 'answered' => 0, 'figures' => [], 'sessions' => []]);

        $this->get('/programs/'.A::id('laserProgram').'/laser-basics')->assertOk()->assertSee('data-testid="noProgramReviews"', false)->assertSeeText('No reviews yet.');
    }

    public function test_a_person_who_does_not_teach_the_program_asks_for_no_summary_and_sees_no_card(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_PROGRAM, 200, ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'yours' => self::yours(null)]));

        $this->get('/programs/'.A::id('laserProgram').'/laser-basics')->assertOk()->assertDontSee('data-testid="programReviews"', false);

        $this->assertSame([], $this->api->callsTo('GET', self::API_PROGRAM.'/sessionReviewSummary'));
    }

    /**
     * What a program says to the person reading it.
     *
     * @param  ?array<string, mixed>  $instructor  Their standing as its instructor; null where they are none.
     * @return array<string, mixed>
     */
    private static function yours(?array $instructor): array
    {
        return ['sessionRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => $instructor, 'instructorApplication' => null, 'mayApply' => false];
    }
}
