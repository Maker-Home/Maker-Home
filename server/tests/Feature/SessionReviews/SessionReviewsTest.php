<?php

declare(strict_types=1);

namespace Tests\Feature\SessionReviews;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewQuestion;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Programs\Programs;
use App\Services\Registrations\Completions;
use App\Services\SessionReviews\SessionReviewNotices;
use App\Support\ActedBy;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\SessionReviews\SessionReviewSettings;
use Illuminate\Support\Facades\DB;

/**
 * Session reviews: asked of each person checked in once a session's attendance is handed in, where its program asks for
 * reviews, answered once keeping the questions as asked, the permission to quote withdrawn by its person, and what a
 * program's reviews say given to its instructors naming nobody (EVT-47).
 */
final class SessionReviewsTest extends SessionReviewsTestCase
{
    public function test_a_new_program_follows_the_setting_until_its_general_change_states_its_own_and_a_visitor_is_not_told_so(): void
    {
        $session = $this->aClass();
        $program = $this->programOf($session);
        [, $manager] = $this->signedIn([Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $this->assertNull($program->reviews_asked);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['reviewsAsked' => false], $manager)->assertStatus(200)->assertJsonPath('reviewsAsked', false);

        $this->assertFalse($this->stored(Program::class)->whereKey($program->id)->sole()->reviews_asked);
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id)->assertJsonMissingPath('reviewsAsked');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['reviewsAsked' => null], $manager)->assertStatus(200)->assertJsonMissingPath('reviewsAsked');
        $this->assertNull($this->stored(Program::class)->whereKey($program->id)->sole()->reviews_asked);
    }

    public function test_a_program_that_states_nothing_asks_as_the_setting_says_and_one_that_states_its_own_asks_as_it_says(): void
    {
        $this->settings->set(SessionReviewSettings::ASKED, false);
        $following = $this->reviewedClass();
        $this->handedIn($following, 1);
        $this->deliver($following);
        $this->assertSame(0, $this->stored(SessionReview::class)->where('session_id', $following->id)->count(), 'A program that states nothing follows the setting.');

        $stating = $this->aClass();
        $program = $this->programOf($stating);
        $changed = DB::transaction(fn (): Program|Refusal => $this->app->make(Programs::class)->change($program, new ProgramChange(null, null, null, false, null, false, null, null, reviewsAsked: true, reviewsAskedSent: true)));
        $this->assertInstanceOf(Program::class, $changed);
        $this->handedIn($stating, 1);
        $this->deliver($stating);
        $this->assertSame(1, $this->stored(SessionReview::class)->where('session_id', $stating->id)->count(), 'A program that states its own yes asks, whatever the setting says.');
    }

    public function test_handing_in_attendance_announces_once_and_asks_each_person_checked_in_once_and_no_no_show(): void
    {
        $session = $this->reviewedClass();
        $registrations = $this->handedIn($session, 2, 1);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $this->attendanceAdmin())->assertStatus(200);

        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::SessionAttendanceSubmitted->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count(), 'A repeat announces nothing more.');
        $this->deliver($session, 2);

        $this->assertSame(2, $this->stored(SessionReview::class)->where('session_id', $session->id)->count(), 'A second delivery asks nobody twice.');
        $this->assertFalse($this->stored(SessionReview::class)->where('registration_id', $registrations['missed'][0]->id)->exists(), 'A no-show is asked nothing.');
        $this->assertSame(['overall', 'recommend', 'instructor', 'pace', 'value', 'space', 'comments'], $this->stored(SessionReviewQuestion::class)->where('session_review_id', $this->reviewOf($registrations['came'][0])->id)->orderBy('position')->pluck('key')->all());
    }

    public function test_a_person_marked_did_not_complete_is_asked_as_well(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$unfinished]] = $this->handedIn($session, 1, 0, function (array $came): void {
            $marked = $this->app->make(Completions::class)->setIncomplete($came[0], 'Left before the hands-on part.', ActedBy::person($this->people->person()), true);
            $this->assertNotInstanceOf(Refusal::class, $marked);
        });
        $this->deliver($session);

        $this->assertNotNull($this->stored(Registration::class)->whereKey($unfinished->id)->sole()->not_completed_at);
        $this->assertTrue($this->stored(SessionReview::class)->where('registration_id', $unfinished->id)->exists());
    }

    public function test_the_registrations_review_is_given_to_its_person_and_not_to_the_classs_instructor_or_an_admin_of_registrations(): void
    {
        $session = $this->reviewedClass();
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);
        $path = '/api/v1/registrations/'.$registration->public_id;

        $this->answered($this->callOperation('GET', $path, headers: $this->asPersonOf($registration)), 200, 'The person')->assertJsonPath('sessionReview.id', $this->reviewOf($registration)->public_id);
        $made = $this->callers->signedIn($instructor);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $roster = $this->answered($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $made['headers']), 200, 'The instructor');
        $this->assertSame($registration->public_id, $roster->json('items.0.id'), 'The instructor reads the registration on the roster.');
        $roster->assertJsonMissingPath('items.0.sessionReview');
        $this->answered($this->callOperation('GET', $path, headers: $this->signedIn([Permission::EventsRegistrationView, Permission::MembersPersonView])[1]), 200, 'The admin')->assertJsonMissingPath('sessionReview');
    }

    public function test_a_program_that_does_not_ask_asks_nothing(): void
    {
        $session = $this->reviewedClass(false);
        $this->handedIn($session, 1);
        $this->deliver($session);

        $this->assertFalse($this->stored(SessionReview::class)->where('session_id', $session->id)->exists());
    }

    public function test_the_ask_goes_at_once_and_the_one_reminder_three_days_after_only_to_whom_has_not_answered(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$answering, $silent]] = $this->handedIn($session, 2);
        $this->deliver($session);
        $this->sendSteps();
        $first = $this->asksOf($this->reviewOf($answering));
        $this->assertCount(1, $first, 'Asked at once.');
        $this->assertStringStartsWith('Safety class one', $first[0]['class']);
        $this->submitReview($this->reviewOf($answering), $this->exchanged($this->secretIn($first[0])))->assertStatus(200);

        $this->travel(2)->days();
        $this->sendSteps();
        $this->assertCount(1, $this->asksOf($this->reviewOf($silent)), 'No reminder before its day.');
        $this->travel(1)->days();
        $this->sendSteps();

        $this->assertCount(2, $this->asksOf($this->reviewOf($silent)), 'The one reminder.');
        $this->assertCount(1, $this->asksOf($this->reviewOf($answering)), 'Whoever answered is reminded of nothing.');
        $this->assertSame(['sent', 'stopped'], $this->app->make(SequenceStepSends::class)->statesOf(SessionReviewNotices::ASKED, $this->reviewOf($answering)->public_id));
    }

    public function test_a_review_is_answered_once_keeps_its_questions_as_asked_and_closes(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$answered, $late]] = $this->handedIn($session, 2);
        $this->deliver($session);
        $this->settings->set(SessionReviewSettings::QUESTIONS, [['key' => 'overall', 'text' => 'How did it go?', 'type' => 'scale']]);
        $as = $this->asPersonOf($answered);

        $this->submitReview($this->reviewOf($answered), $as, true, [['key' => 'overall', 'rating' => 5], ['key' => 'comments', 'words' => 'Loved it.']])
            ->assertStatus(200)->assertJsonPath('state', 'answered')->assertJsonPath('quotable', true)
            ->assertJsonPath('questions.0.text', 'Overall, how was the class?')->assertJsonPath('questions.0.rating', 5)->assertJsonPath('questions.6.words', 'Loved it.')->assertJsonPath('questions.1.yes', null);
        $this->submitReview($this->reviewOf($answered), $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyAnswered');
        $this->submitReview($this->reviewOf($late), $this->asPersonOf($late), null, [['key' => 'overall', 'yes' => true]])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->travel(SessionReviewSettings::DEFAULT_OPEN_DAYS)->days();
        $this->submitReview($this->reviewOf($late), $this->asPersonOf($late))->assertStatus(422)->assertJsonPath('error.code', 'reviewClosed');
        $this->assertNull($this->reviewOf($late)->answered_at);
    }

    public function test_the_person_withdraws_their_leave_to_quote_and_gives_none_back(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);
        $as = $this->asPersonOf($registration);
        $this->submitReview($this->reviewOf($registration), $as, true)->assertStatus(200);

        $this->withdrawQuote($this->reviewOf($registration), $as)->assertStatus(200)->assertJsonPath('quotable', false);
        $this->callOperationFromRead('PATCH', '/api/v1/sessionReviews/'.$this->reviewOf($registration)->public_id, ['quotable' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->assertFalse($this->reviewOf($registration)->quotable);
    }

    public function test_an_instructor_reads_their_programs_summary_naming_nobody_and_nothing_of_a_class_under_the_fewest(): void
    {
        $session = $this->reviewedClass();
        $small = $this->aClass(10, programId: $this->programOf($session)->public_id);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        ['came' => $came] = $this->handedIn($session, 3);
        $this->deliver($session);
        foreach ($came as $index => $registration) {
            $this->submitReview($this->reviewOf($registration), $this->asPersonOf($registration), null, [['key' => 'overall', 'rating' => 3 + $index], ['key' => 'recommend', 'yes' => $index > 0], ['key' => 'comments', 'words' => 'Comment '.$index]])->assertStatus(200);
        }
        ['came' => [$alone]] = $this->handedIn($small, 1);
        $this->deliver($small);
        $this->submitReview($this->reviewOf($alone), $this->asPersonOf($alone), null, [['key' => 'overall', 'rating' => 1], ['key' => 'comments', 'words' => 'Only me']])->assertStatus(200);

        $teacher = $this->signedIn(person: $instructor)[1];
        $program = '/api/v1/programs/'.$this->programOf($session)->public_id;
        $summary = $this->callOperation('GET', $program.'/sessionReviewSummary?include=sessions', headers: $teacher)->assertStatus(200);

        $this->assertSame([3, 4.0, 67], [$summary->json('answered'), $summary->json('figures.0.mean'), $summary->json('figures.1.yesPercent')], 'The program counts the class enough people answered, and not the small one.');
        $classes = static fn (array $sessions): array => array_map(static fn (array $one): array => [$one['shown'], $one['answered'], $one['comments'][0]['words'] ?? []], $sessions);
        $this->assertSame([[false, 1, []], [true, 3, ['Comment 0', 'Comment 1', 'Comment 2']]], $classes((array) $summary->json('included.sessions.items')));
        $first = $this->callOperation('GET', $program.'/reviewedSessions?limit=1', headers: $teacher)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $next = $this->callOperation('GET', $program.'/reviewedSessions?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $teacher)->assertStatus(200);
        $this->assertSame([[[false, 1, []]], [[true, 3, ['Comment 0', 'Comment 1', 'Comment 2']]], null], [$classes((array) $first->json('items')), $classes((array) $next->json('items')), $next->json('nextCursor')], 'The newest first, a page at a time.');
        $this->callOperation('GET', $program.'/reviewedSessions', headers: $this->signedIn()[1])->assertStatus(403);
        $this->assertStringNotContainsString('Only me', (string) $summary->getContent());
        $this->assertStringNotContainsString($this->reviewOf($came[0])->public_id, (string) $summary->getContent(), 'No review is named.');
    }

    public function test_the_reports_give_the_figures_and_the_words_with_the_name_only_to_a_reader_of_every_person_and_filter_the_quotable(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$quoted, $private]] = $this->handedIn($session, 2);
        $this->deliver($session);
        $this->submitReview($this->reviewOf($quoted), $this->asPersonOf($quoted), true, [['key' => 'overall', 'rating' => 5], ['key' => 'comments', 'words' => 'Quote me.']])->assertStatus(200);
        $this->submitReview($this->reviewOf($private), $this->asPersonOf($private), false, [['key' => 'overall', 'rating' => 2]])->assertStatus(200);
        $day = $this->today->format('Y-m-d');
        $this->travel(1)->days();
        $until = $this->app->make(MembershipDays::class)->today();

        $figures = $this->rowsOf('sessionReviews', ['from' => $day, 'to' => $until, 'parameters' => ['programId' => $this->programOf($session)->public_id]], $this->reviewsAdmin());
        $this->assertSame([2, 2, '3.5'], [$figures[0]['asked'], $figures[0]['answered'], $figures[0]['answerOverall']]);

        $named = $this->rowsOf('sessionReviewComments', ['from' => $day, 'to' => $until, 'parameters' => ['quotable' => 'yes', 'programId' => $this->programOf($session)->public_id]], $this->reviewsAdmin());
        $this->assertSame(['Quote me.'], array_column($named, 'answerComments'));
        $this->assertIsString($named[0]['writtenBy']);
        $blind = $this->rowsOf('sessionReviewComments', ['from' => $day, 'to' => $until, 'parameters' => ['quotable' => 'yes', 'programId' => $this->programOf($session)->public_id]], $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionReviewView])[1]);
        $this->assertSame(['Quote me.', null], [$blind[0]['answerComments'], $blind[0]['writtenBy'] ?? null], 'The words, without the name.');
    }

    /**
     * The rows of a run of a report, each as its cells by column.
     *
     * @param  string  $report  The report's key.
     * @param  array<string, mixed>  $body  The run's period and parameters.
     * @param  array<string, string>  $as  Who runs it.
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $report, array $body, array $as): array
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as);
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('done', $response->json('state'), (string) $response->getContent());

        return array_values(array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), (array) $response->json('result.rows')));
    }
}
