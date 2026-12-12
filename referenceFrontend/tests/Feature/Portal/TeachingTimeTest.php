<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Services\Portal\TeachingTime;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * The instructor's own time on a class's card (docs/design.md POR-12, INS-2), with the client faked: the
 * line in each of its states at the last meeting, with Start class until it is pressed and no End class
 * beside the combined submit; nothing drawn where the list gives no entry for the person; Submit
 * attendance reading Submit attendance and end class where the list gives entries, as it does only for a
 * timed class, and Submit attendance where it gives none; at a meeting before the last no submit, and End
 * class once started for a timed class, neither for one that is not; Start class and End class calling its one operation for this person and this meeting and coming back to the
 * card at it; a refusal shown at the top; the lead to the second factor; and a class of several meetings
 * showing the chosen meeting's own time.
 */
final class TeachingTimeTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'woodClass';

    /** Now, for every test: half past six this evening, where the organization is, after the class's start. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(18, 30);
        $this->travelTo($this->now);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
    }

    /**
     * Script the class the person teaches, its last meeting this evening, or its first where asked, with
     * an empty roster.
     *
     * @param  int  $meetings  How many meetings, a week apart.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @param  bool  $firstTonight  Whether its first meeting is this evening, the others yet to come.
     */
    private function scriptClass(int $meetings = 1, array $fields = [], bool $firstTonight = false): void
    {
        $starts = $this->now->modify('-'.($firstTonight ? 0 : 7 * ($meetings - 1)).' days')->setTime(18, 0);
        $event = C::event(self::CLASS_WORD, 'Woodshop basics', $starts, [
            'etag' => '"r502ef5f692655682e655f5aeb538d443"',
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => $this->personId, 'etag' => '"r48be27a9c9dc1bc0380033915771ab70"', 'name' => 'Sample Member', 'photoUrl' => null]],
            'registeredCount' => 0,
        ], $meetings);
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/events/'.$id, 200, ['etag' => '"r1ceb136216c974621ca23960a727ffed"', ...$event, ...$fields]);
        $this->api->respond('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list([]));
    }

    /**
     * One instructor's time entry at a meeting, as the list and the two presses answer it.
     *
     * @param  string  $personId  The instructor.
     * @param  string  $meetingWord  The meeting's word.
     * @param  ?string  $started  When they started, as a time of today; null for not recorded.
     * @param  ?string  $stopped  When they stopped, as a time of today; null for not recorded.
     * @return array<string, mixed>
     */
    private function entry(string $personId, string $meetingWord, ?string $started, ?string $stopped): array
    {
        $at = fn (?string $time): ?string => $time === null ? null : $this->now->setTimeFromTimeString($time)->format(C::MOMENT);

        return [
            'etag' => '"r984ecfacf580a45093dc867ce98fc688"',
            'eventId' => A::id(self::CLASS_WORD), 'meetingId' => A::id($meetingWord), 'instructor' => ['id' => $personId, 'etag' => '"r7950cb73e05fd1e057596a15fbfaa29b"', 'name' => 'Sample Member'],
            'scheduledStartsAt' => $this->now->setTime(18, 0)->format(C::MOMENT), 'scheduledEndsAt' => $this->now->setTime(20, 0)->format(C::MOMENT),
            'startedAt' => $at($started), 'stoppedAt' => $at($stopped), 'correction' => null,
        ];
    }

    /**
     * Script the class's time entries.
     *
     * @param  list<array<string, mixed>>  $entries  The entries.
     */
    private function scriptEntries(array $entries): void
    {
        $this->api->respond('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list($entries));
    }

    /**
     * The card's address at a meeting.
     *
     * @param  string  $meetingWord  The meeting's word.
     */
    private static function card(string $meetingWord = self::CLASS_WORD.'m0'): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id($meetingWord);
    }

    /**
     * The line's states: the times recorded, whether attendance is submitted, the words drawn, and
     * whether Start class is offered.
     *
     * @return array<string, array{?string, ?string, bool, ?string, bool}>
     */
    public static function states(): array
    {
        return [
            'nothing recorded' => [null, null, false, null, true],
            'started' => ['18:02', null, false, 'Started 6:02 pm', false],
            'submitted, both recorded' => ['18:02', '20:05', true, 'Started 6:02 pm. Ended 8:05 pm.', false],
            'submitted, stop missing' => ['18:02', null, true, 'Started 6:02 pm. Not recorded. The scheduled time stands.', false],
            'submitted, nothing recorded' => [null, null, true, 'Not recorded. The scheduled time stands.', false],
            'corrected, stop with no start' => [null, '20:05', true, 'Start not recorded. Ended 8:05 pm.', false],
        ];
    }

    #[DataProvider('states')]
    public function test_the_line_says_what_is_recorded_and_offers_start_class_until_it_is_pressed(?string $started, ?string $stopped, bool $submitted, ?string $words, bool $start): void
    {
        $this->scriptClass(1, $submitted ? ['attendanceSubmittedAt' => $this->now->format(C::MOMENT)] : []);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', $started, $stopped)]);

        $page = $this->get(self::card())->assertOk();

        if ($words === null) {
            $page->assertDontSee('data-testid="teachingTimeWords"', false);
        } elseif ($submitted) {
            $page->assertSee('data-testid="attendanceSubmitted"', false)->assertSeeText($words);
        } else {
            $page->assertSee('data-testid="teachingTimeWords">'.$words.'</span>', false);
        }
        $this->assertSame($start, str_contains((string) $page->getContent(), 'action="'.self::card().'/start"'), 'Start class');
        $this->assertStringNotContainsString(self::card().'/end', (string) $page->getContent(), 'No button ends the class.');
        $page->assertDontSeeText('End class');
    }

    public function test_where_the_list_gives_entries_submit_reads_submit_attendance_and_end_class(): void
    {
        $this->scriptClass();
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', null)]);

        $this->get(self::card())->assertOk()->assertSee('data-testid="submitAttendance"', false)
            ->assertSeeTextInOrder(['Submit attendance and end class', 'Submit attendance and end class?', 'Submit attendance and end class']);
    }

    public function test_where_the_list_gives_no_entry_nothing_is_drawn_and_submit_reads_submit_attendance(): void
    {
        $this->scriptClass();
        $this->scriptEntries([]);

        $this->get(self::card())->assertOk()->assertDontSee('data-testid="teachingTime"', false)->assertDontSeeText('Start class')
            ->assertSeeTextInOrder(['Submit attendance', 'Submit attendance?'])->assertDontSeeText('end class');
    }

    public function test_at_a_meeting_before_the_last_no_submit_is_drawn_and_a_timed_class_offers_end_class_once_started(): void
    {
        $this->scriptClass(3, [], true);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', null)]);

        $page = $this->get(self::card())->assertOk()->assertDontSee('data-testid="submitAttendance"', false)->assertDontSeeText('Submit attendance')
            ->assertSee('data-testid="teachingTimeWords">Started 6:02 pm</span>', false)->assertSee('action="'.self::card().'/end"', false);
        $page->assertSeeTextInOrder(['End class', 'End class?']);
    }

    public function test_at_a_meeting_before_the_last_an_ended_class_reads_both_times_and_offers_no_end_class(): void
    {
        $this->scriptClass(3, [], true);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', '20:05')]);

        $this->get(self::card())->assertOk()->assertSee('data-testid="teachingTimeWords">Started 6:02 pm. Ended 8:05 pm.</span>', false)
            ->assertDontSee('action="'.self::card().'/end"', false);
    }

    public function test_at_a_meeting_before_the_last_a_class_that_is_not_timed_has_neither_button(): void
    {
        $this->scriptClass(3, [], true);
        $this->scriptEntries([]);

        $this->get(self::card())->assertOk()->assertDontSee('data-testid="submitAttendance"', false)->assertDontSeeText('Submit attendance')
            ->assertDontSeeText('End class')->assertDontSee('data-testid="teachingTime"', false);
    }

    public function test_nothing_is_drawn_where_the_list_gives_no_entry_for_the_person(): void
    {
        $this->scriptClass();
        $this->scriptEntries([$this->entry(A::id('otherInstructor'), self::CLASS_WORD.'m0', '18:02', null)]);

        $this->get(self::card())->assertOk()->assertDontSee('data-testid="teachingTime"', false)->assertDontSeeText('Start class');

        $calls = $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries');
        $this->assertCount(1, $calls);
        $this->assertSame(A::id(self::CLASS_WORD.'m0'), $calls[0]['query']['meetingId']);
    }

    public function test_each_press_calls_its_operation_for_this_person_and_this_meeting_and_comes_back_to_the_card(): void
    {
        $meeting = A::id(self::CLASS_WORD.'m0');
        foreach (['start' => ['18:02', null], 'end' => ['18:02', '20:05']] as $press => [$started, $stopped]) {
            $path = '/api/v1/eventMeetings/'.$meeting.'/timeEntries/'.$this->personId.'/'.$press;
            $this->api->respond('POST', $path, 200, $this->entry($this->personId, self::CLASS_WORD.'m0', $started, $stopped));

            $this->from(self::card())->put(self::card().'/'.$press)->assertRedirect(self::card());

            $this->assertCount(1, $this->api->callsTo('POST', $path), $press);
        }
    }

    public function test_start_class_in_place_redraws_the_top_with_the_time_and_offers_end_class(): void
    {
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->api->respond('POST', '/api/v1/eventMeetings/'.$meeting.'/timeEntries/'.$this->personId.'/start', 200, $this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', null));
        $this->scriptClass(3, [], true);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', null)]);

        $this->call('PUT', self::card().'/start', [], [], [], InPlace::pressed(ShowTeachingCard::TIME, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::TIME))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.TeachingTime::STARTED.'</div>', $html, 'Start class says so as the notice.');
        $parts = InPlace::parts($html, ShowTeachingCard::TIME);
        $this->assertStringContainsString('Started 6:02 pm', $parts['cardFacts']);
        $this->assertStringNotContainsString('Start class</button>', $parts['cardTime']);
        $this->assertMatchesRegularExpression('#action="'.preg_quote(self::card(), '#').'/end" data-mh-target="'.ShowTeachingCard::TIME.'"\s*>#', $parts['cardTime'], 'End class asks first, and names the same parts.');
    }

    public function test_end_class_in_place_redraws_the_top_with_both_times(): void
    {
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->api->respond('POST', '/api/v1/eventMeetings/'.$meeting.'/timeEntries/'.$this->personId.'/end', 200, $this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', '20:05'));
        $this->scriptClass(3, [], true);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', '20:05')]);

        $this->call('PUT', self::card().'/end', [], [], [], InPlace::pressed(ShowTeachingCard::TIME, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::TIME))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.TeachingTime::ENDED.'</div>', $html, 'End class says so as the notice.');
        $parts = InPlace::parts($html, ShowTeachingCard::TIME);
        $this->assertStringContainsString('8:05 pm', $parts['cardFacts']);
        $this->assertStringNotContainsString('End class', $parts['cardTime']);
    }

    public function test_a_refused_press_is_shown_over_start_class_in_the_servers_words(): void
    {
        $this->scriptClass();
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', null, null)]);
        $this->api->respond('POST', '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/start', 422, A::refusal('notTeachingTime', 'This meeting is not on today.'));

        $this->from(self::card())->put(self::card().'/start')->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="timeRefused"', false)
            ->assertSeeTextInOrder(['This meeting is not on today.', 'Start class']);
    }

    public function test_a_press_refused_for_the_second_factor_goes_back_to_the_card_with_the_dialog(): void
    {
        $this->api->respond('POST', '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/start', 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $this->from(self::card())->put(self::card().'/start')->assertRedirect(self::card());

        $this->assertIsArray(session(Reauthentications::DIALOG_KEY), 'The card draws the dialog.');
    }

    public function test_a_class_of_several_meetings_shows_the_chosen_meetings_own_time(): void
    {
        $this->scriptClass(3);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', '20:05'), $this->entry($this->personId, self::CLASS_WORD.'m2', '18:04', null)]);

        $this->get(self::card(self::CLASS_WORD.'m2'))->assertOk()->assertSee('data-testid="teachingTimeWords">Started 6:04 pm</span>', false)
            ->assertDontSeeText('Ended 8:05 pm');

        $calls = $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries');
        $this->assertSame(A::id(self::CLASS_WORD.'m2'), $calls[0]['query']['meetingId']);
    }
}
