<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The instructor's own time on a class's card (docs/design.md POR-12, INS-2), with the client faked: the
 * line in each of its states; nothing drawn where the list gives no entry for the person; Start class and
 * End class each calling its one operation for this person and this meeting and coming back to the card
 * at it; a refusal shown at the top; the lead to the second factor; and a class of several meetings
 * showing the chosen meeting's own time.
 */
final class TeachingTimeTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'woodClass';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
    }

    /**
     * Script the class the person teaches, this evening or from a week ago, with an empty roster.
     *
     * @param  int  $meetings  How many meetings, a week apart.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private function scriptClass(int $meetings = 1, array $fields = []): void
    {
        $starts = $this->now->modify('-'.(7 * ($meetings - 1)).' days')->setTime(18, 0);
        $event = C::event(self::CLASS_WORD, 'Woodshop basics', $starts, [
            'priceFor' => 'member',
            'yours' => ['registrationId' => null, 'registrationState' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => null, 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'restsOn' => [], 'heldUp' => [], 'mayMoveOrCancel' => false],
            'instructors' => [['id' => $this->personId, 'name' => 'Sample Member', 'hasPhoto' => false]],
            'registeredCount' => 0,
        ], $meetings);
        $id = A::id(self::CLASS_WORD);
        $this->api->answer('GET', '/api/v1/events/'.$id, 200, [...$event, ...$fields]);
        $this->api->answer('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list([]));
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
            'eventId' => A::id(self::CLASS_WORD), 'meetingId' => A::id($meetingWord), 'instructor' => ['id' => $personId, 'name' => 'Sample Member'],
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
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list($entries));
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
     * whether Start class and End class are offered.
     *
     * @return array<string, array{?string, ?string, bool, ?string, bool, bool}>
     */
    public static function states(): array
    {
        return [
            'nothing recorded' => [null, null, false, null, true, false],
            'started' => ['18:02', null, false, 'Started 6:02 pm', false, true],
            'both recorded' => ['18:02', '20:05', false, 'Started 6:02 pm. Ended 8:05 pm.', false, false],
            'submitted, stop missing' => ['18:02', null, true, 'Started 6:02 pm. Not recorded. The scheduled time stands.', false, false],
            'submitted, nothing recorded' => [null, null, true, 'Not recorded. The scheduled time stands.', false, false],
            'stop with no start' => [null, '20:05', false, 'Start not recorded. Ended 8:05 pm.', false, false],
        ];
    }

    #[DataProvider('states')]
    public function test_the_line_says_what_is_recorded_and_offers_the_press_still_to_make(?string $started, ?string $stopped, bool $submitted, ?string $words, bool $start, bool $end): void
    {
        $this->scriptClass(1, $submitted ? ['attendanceSubmittedAt' => $this->now->format(C::MOMENT)] : []);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', $started, $stopped)]);

        $page = $this->get(self::card())->assertOk()->assertSee('data-testid="teachingTime"', false);

        if ($words === null) {
            $page->assertDontSee('data-testid="teachingTimeWords"', false);
        } else {
            $page->assertSee('data-testid="teachingTimeWords">'.$words.'</p>', false);
        }
        $this->assertSame($start, str_contains((string) $page->getContent(), 'action="'.self::card().'/start"'), 'Start class');
        $this->assertSame($end, str_contains((string) $page->getContent(), 'action="'.self::card().'/end"'), 'End class');
        if ($end) {
            $page->assertSeeTextInOrder(['End class', 'End class?']);
        }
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
            $this->api->answer('PUT', $path, 200, $this->entry($this->personId, self::CLASS_WORD.'m0', $started, $stopped));

            $this->from(self::card())->put(self::card().'/'.$press)->assertRedirect(self::card());

            $this->assertCount(1, $this->api->callsTo('PUT', $path), $press);
        }
    }

    public function test_a_refused_press_is_shown_at_the_top_in_the_servers_words(): void
    {
        $this->scriptClass();
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', null, null)]);
        $this->api->answer('PUT', '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/start', 422, A::refusal('notTeachingTime', 'This meeting is not on today.'));

        $this->from(self::card())->put(self::card().'/start')->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="markRefused"', false)
            ->assertSeeTextInOrder(['This meeting is not on today.', 'Start class']);
    }

    public function test_a_press_refused_for_the_second_factor_goes_back_to_the_card_with_the_dialog(): void
    {
        $this->api->answer('PUT', '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/end', 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $this->from(self::card())->put(self::card().'/end')->assertRedirect(self::card());

        $this->assertIsArray(session(Reauthentications::DIALOG_KEY), 'The card draws the dialog.');
    }

    public function test_a_class_of_several_meetings_shows_the_chosen_meetings_own_time(): void
    {
        $this->scriptClass(3);
        $this->scriptEntries([$this->entry($this->personId, self::CLASS_WORD.'m0', '18:02', '20:05'), $this->entry($this->personId, self::CLASS_WORD.'m2', '18:04', null)]);

        $this->get(self::card(self::CLASS_WORD.'m2'))->assertOk()->assertSee('data-testid="teachingTimeWords">Started 6:04 pm</p>', false)
            ->assertSee('action="'.self::card(self::CLASS_WORD.'m2').'/end"', false)->assertDontSeeText('Ended 8:05 pm');

        $calls = $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries');
        $this->assertSame(A::id(self::CLASS_WORD.'m2'), $calls[0]['query']['meetingId']);
    }
}
