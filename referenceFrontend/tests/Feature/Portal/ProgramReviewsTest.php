<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\ProgramAnswers;
use Tests\Support\SessionReviewAnswers as R;

/**
 * The card Reviews on a program's page in the portal, with the client faked: an instructor of the program reads its
 * figures and each class newest first, older classes by the pager, a class under the minimum saying so without its answers, each class's pictures
 * marked waiting for approval or on the website, and a person who does not teach the program not given the summary
 * (EVT-47).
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

    public function test_older_classes_are_reached_by_the_pager_from_the_list_of_the_reviewed_classes(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_PROGRAM, 200, ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'yours' => self::yours(['active' => true])]));
        $summary = R::summary();
        [$older, $newer] = $summary['included']['sessions']['items'];
        $summary['included']['sessions']['items'] = [$newer];
        $summary['included']['sessions']['nextCursor'] = 'olderClasses';
        $this->api->respond('GET', self::API_PROGRAM.'/sessionReviewSummary', 200, $summary);

        $first = $this->get('/programs/'.A::id('laserProgram').'/laser-basics')->assertOk()->assertSeeText('Asked 5 · Answered 2')->assertDontSeeText('Asked 6 · Answered 4');
        $first->assertSee('reviewsCursor=olderClasses', false)->assertSee('data-mh-target="programReviews"', false);

        $this->api->respond('GET', self::API_PROGRAM, 200, ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'yours' => self::yours(['active' => true])]));
        $this->api->respond('GET', self::API_PROGRAM.'/sessionReviewSummary', 200, $summary);
        $this->api->respond('GET', self::API_PROGRAM.'/reviewedSessions', 200, ['items' => [$older], 'nextCursor' => null, 'previousCursor' => 'newerClasses', 'totalSize' => 2]);

        $this->get('/programs/'.A::id('laserProgram').'/laser-basics?reviewsCursor=olderClasses')->assertOk()->assertSeeText('Asked 6 · Answered 4')->assertDontSeeText('Asked 5 · Answered 2')->assertSeeText('First page');
        $this->assertSame(['olderClasses'], array_map(static fn (array $call): mixed => $call['query']['cursor'] ?? null, $this->api->callsTo('GET', self::API_PROGRAM.'/reviewedSessions')));
    }

    public function test_a_program_with_no_review_yet_says_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::API_PROGRAM, 200, ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'yours' => self::yours(['active' => true])]));
        $this->api->respond('GET', self::API_PROGRAM.'/sessionReviewSummary', 200, IncludedPages::fold(['etag' => '"r1e35f04dc46809b5543513522f7f3b5e"', ...R::summary(), 'answered' => 0, 'figures' => [], 'sessions' => []], ['sessions']));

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
