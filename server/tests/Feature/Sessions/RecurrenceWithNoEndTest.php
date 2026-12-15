<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Jobs\Sessions\MakeRecurringSessions;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Programs\Programs;
use App\Support\Sessions\SessionSettings;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;

/**
 * A recurrence that never ends (docs/design.md EVT-15): repeatSession sent no count and no end day makes the
 * sessions within the setting's days of today, and keeps the rule; each day the job makes the next, each a
 * copy of the run's last session that is not canceled, and none where a repeat would be refused, which it
 * logs at error with the run's first session and the day, on every run until it is settled. A run whose rule
 * a cancel of this and following sessions ended, or that ends by a count or a day, is passed over, and a run
 * that never ends is not repeated again. The job's statements over runs that need nothing do not grow with
 * their number.
 *
 * The job makes no date already gone, never skips a date nobody moved (a latest session moved earlier by more
 * than half the interval has the date it left made again, which is accepted), and
 * makes at most 366 sessions a run; the days ahead are 30 to 366. A rule with no session made yet is ended by a
 * cancel of this and following sessions. One run that fails is logged with its run and leaves the others
 * made. The raised setting's test makes hundreds of sessions, so it is in the group slow.
 *
 * The tests share one database with no rollback, and the job reads every run of it: each sets the days
 * ahead to their floor, uses a weekly rule, and at the end cancels every session of its run that is coming,
 * which ends its rule.
 */
final class RecurrenceWithNoEndTest extends SessionsTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SessionSettings::RECURRENCE_DAYS_AHEAD, SessionSettings::FEWEST_RECURRENCE_DAYS_AHEAD);
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
    }

    public function test_a_repeat_with_no_end_makes_the_events_within_the_days_ahead_and_the_job_adds_each_next_date_once(): void
    {
        [, $as] = $this->admin();
        $night = $this->night('Never night');

        $made = (array) $this->repeat($night, $as)->assertStatus(201)->json('items');

        $this->assertSame([$this->day(9), $this->day(16), $this->day(23), $this->day(30)], array_map(fn (array $session): string => $this->dayOfMoment((string) $session['startsAt']), $made), 'The events within thirty days of today.');
        $this->assertSame(['frequency' => 'weekly', 'interval' => 1, 'byDay' => [$this->weekday(2)], 'byMonthDay' => [], 'count' => null, 'until' => null], self::withoutTags($made[0]['recurrence']));
        $this->job();
        $this->assertSame(4, $this->runCount($night), 'Nothing is due yet.');

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();
        $this->assertSame([$this->day(2), $this->day(9), $this->day(16), $this->day(23), $this->day(30), $this->day(37)], $this->runDays($night));
        $last = $this->lastOf($night);
        $this->assertSame([$night->title, $night->published_at !== null, $night->first_of_run_session_id ?? $night->id], [$last->title, $last->published_at !== null, $last->first_of_run_session_id]);
        $this->assertTrue($this->log->has('info', 'Events of a recurrence that never ends were made'));
        $this->job();
        $this->assertSame(5, $this->runCount($night), 'A second run on the same day makes nothing.');

        $this->endRun($night);
    }

    public function test_the_next_date_copies_the_last_event_that_is_not_canceled_with_its_facts_instructors_links_place_and_access(): void
    {
        [, $as] = $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);
        $night = $this->night('Never copied night');
        $made = (array) $this->repeat($night, $as)->assertStatus(201)->json('items');
        $source = (string) $made[2]['id'];
        $teacher = $this->people->person();
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$source, ['note' => 'Never copied, changed'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$source.'/instructors', ['personIds' => [$teacher->public_id]], $as)->assertStatus(200);
        $links = [['title' => 'Slides', 'description' => '', 'url' => 'https://slides.example.com/never-night']];
        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$source.'/links', ['links' => $links], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$source, ['access' => ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 1200, 'instructorFirstAtOutsideDoors' => false]], $as)->assertStatus(200);
        $moving = (array) $made[2];
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$source, ['startsAt' => $moving['startsAt'], 'endsAt' => $moving['endsAt'], 'place' => ['type' => 'elsewhere', 'words' => 'The back yard'], 'reason' => 'The room is being painted.'], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$made[3]['id'].'/cancel', ['reason' => 'A holiday.'], $as)->assertStatus(200);

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();

        $last = $this->lastOf($night);
        $this->assertSame($this->day(37), $this->runDays($night)[5]);
        [, $as] = $this->admin();
        $response = $this->callOperation('GET', '/api/v1/sessions/'.$last->public_id, headers: $as)->assertStatus(200);
        $this->assertSame('Never copied, changed', $response->json('note'));
        $this->assertSame('The back yard', $response->json('place.words'));
        $this->assertSame([900, 1200], [$last->access_starts_before_seconds, $last->access_ends_after_seconds]);
        $this->assertSame([$teacher->id], $this->stored(SessionInstructor::class)->where('session_id', $last->id)->pluck('person_id')->all());
        $this->assertSame('published', $response->json('state'));
        $this->assertSame($links, $response->json('links'), 'The next date lists the links of the event it copies.');

        $this->endRun($night);
    }

    public function test_a_clash_on_the_next_date_makes_none_and_is_logged_at_error_until_the_clash_is_gone(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $night = $this->sessions->event('Never clashing night', [$this->ground->category()], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->repeat($night, $as)->assertStatus(201);
        $other = $this->sessions->event('Never in the way', [$this->ground->category()], SessionFixture::area($area), $this->at(37, 19), ['registration' => SessionRegistration::None]);

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();

        $this->assertSame(4, $this->runCount($night), 'Nothing is made into a held area.');
        $errors = $this->errorsOf($night);
        $this->assertCount(1, $errors);
        $this->assertSame('An event of a recurrence that never ends was not made', $errors[0]['message']);
        $this->assertSame([$night->public_id, $this->day(37), 'areaClash'], [$errors[0]['context']['sessionId'], $errors[0]['context']['day'], $errors[0]['context']['code']]);
        $this->assertIsString($errors[0]['context']['words']);

        [, $as] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$other->public_id.'/cancel', ['reason' => 'Moved elsewhere.'], $as)->assertStatus(200);
        $this->job();
        $this->assertSame([$this->day(2), $this->day(9), $this->day(16), $this->day(23), $this->day(30), $this->day(37)], $this->runDays($night), 'Once the clash is gone the next run makes it.');

        $this->endRun($night);
    }

    public function test_a_published_class_whose_instructor_was_taken_off_makes_none(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('Never class', [$this->ground->category()], self::elsewhere(), $this->at(2), ['programId' => $program->id], instructors: [$this->people->person()]);
        $this->repeat($session, $as)->assertStatus(201);
        $this->sessions->withoutInstructors($this->lastOf($session));

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();

        $this->assertSame(4, $this->runCount($session));
        $this->assertSame(['sessionIncomplete'], array_map(static fn (array $entry): mixed => $entry['context']['code'], $this->errorsOf($session)));

        $this->endRun($session);
    }

    public function test_a_rule_ended_by_a_cancel_of_this_and_following_events_and_a_rule_with_an_end_are_passed_over(): void
    {
        [, $as] = $this->admin();
        $ended = $this->night('Never ended night');
        $made = (array) $this->repeat($ended, $as)->assertStatus(201)->json('items');
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$made[2]['id'].'/cancel', ['reason' => 'The season is over.', 'range' => 'thisAndFollowing'], $as)->assertStatus(200);
        $counted = $this->night('Counted night');
        $this->repeat($counted, $as, ['count' => 3])->assertStatus(201);
        $dated = $this->night('Dated night');
        $this->repeat($dated, $as, ['until' => $this->day(16)])->assertStatus(201);

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();

        $this->assertSame([4, 2, 2], [$this->runCount($ended), $this->runCount($counted), $this->runCount($dated)]);
        $this->assertSame([], [...$this->errorsOf($ended), ...$this->errorsOf($counted), ...$this->errorsOf($dated)]);

        $this->endRun($counted);
        $this->endRun($dated);
    }

    public function test_a_run_that_never_ends_is_not_repeated_again(): void
    {
        [, $as] = $this->admin();
        $night = $this->night('Never repeated night');
        $made = (array) $this->repeat($night, $as)->assertStatus(201)->json('items');

        $this->repeat((string) $made[3]['id'], $as, ['count' => 2])->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields', ['recurrence' => 'This run repeats with no end. Cancel this and following events to end it first.']);
        $this->assertSame(4, $this->runCount($night));

        $this->endRun($night);
    }

    public function test_the_days_ahead_are_thirty_to_366_and_a_lowered_setting_makes_nothing_until_it_is_reached(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $this->assertSame('This setting is a whole number from 30 to 366.', $checks->problem(SessionSettings::RECURRENCE_DAYS_AHEAD, 29));
        $this->assertSame('This setting is a whole number from 30 to 366.', $checks->problem(SessionSettings::RECURRENCE_DAYS_AHEAD, 367));
        $this->assertNull($checks->problem(SessionSettings::RECURRENCE_DAYS_AHEAD, 30));
        $this->assertNull($checks->problem(SessionSettings::RECURRENCE_DAYS_AHEAD, 366));

        [, $as] = $this->admin();
        $this->settings->set(SessionSettings::RECURRENCE_DAYS_AHEAD, 60);
        $night = $this->night('Never lowered night');
        $this->assertCount(8, (array) $this->repeat($night, $as)->assertStatus(201)->json('items'), 'Through sixty days.');
        $this->settings->set(SessionSettings::RECURRENCE_DAYS_AHEAD, 30);
        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();

        $this->assertSame(8, $this->runCount($night), 'Nothing is made, and nothing is taken away, until the days ahead reach past the latest event.');
        $this->assertSame([], $this->errorsOf($night));

        $this->endRun($night);
    }

    #[Group('slow')]
    public function test_a_raised_setting_makes_at_most_366_events_a_run_and_the_next_run_makes_the_rest(): void
    {
        [, $as] = $this->admin();
        $daily = $this->sessions->event('Never daily night', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$daily->public_id.'/repeat', ['recurrence' => ['frequency' => 'daily']], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame(28, $this->runCount($daily));
        $this->settings->set(SessionSettings::RECURRENCE_DAYS_AHEAD, SessionSettings::MOST_RECURRENCE_DAYS_AHEAD);
        $this->travelTo(CarbonImmutable::now()->addDays(60));

        $this->job();
        $days = $this->runDays($daily);
        $this->assertSame(28 + 366, $this->runCount($daily), 'One run makes 366 at most.');
        $this->assertSame([$this->day(60), $this->day(425)], [$days[29], $days[count($days) - 1]], 'From today, the nearest first.');
        $this->job();
        $this->assertSame(28 + 367, $this->runCount($daily), 'The next run makes the last day.');

        $this->endRun($daily);
    }

    public function test_the_job_makes_no_date_already_gone(): void
    {
        [, $as] = $this->admin();
        $night = $this->night('Never late night');
        $this->repeat($night, $as)->assertStatus(201);

        $this->travelTo(CarbonImmutable::now()->addDays(60));
        $this->job();

        $this->assertSame([$this->day(2), $this->day(9), $this->day(16), $this->day(23), $this->day(30), $this->day(65), $this->day(72), $this->day(79), $this->day(86)], $this->runDays($night), 'The days between are gone and are not made.');

        $this->endRun($night);
    }

    /**
     * How far the latest session of a weekly run, on day 30, is moved by hand, and the days of the run after two
     * runs of the job a week apart.
     *
     * @return array<string, array{0: int, 1: list<int>}>
     */
    public static function latestMoves(): array
    {
        return [
            '2 days earlier: the date it left is not made again' => [-2, [2, 9, 16, 23, 28, 37, 44]],
            '2 days later: the next dates' => [2, [2, 9, 16, 23, 32, 37, 44]],
            '4 days later: the next date is still made' => [4, [2, 9, 16, 23, 34, 37, 44]],
            '9 days later: the date it was moved past is not made' => [9, [2, 9, 16, 23, 39, 44]],
            // Past half the interval a move earlier cannot be told from a move later from the date before:
            // the date it left is made again, which is accepted, since a date is never skipped.
            '4 days earlier: the date it left is made again, accepted' => [-4, [2, 9, 16, 23, 26, 30, 37, 44]],
            '6 days earlier: the date it left is made again, accepted' => [-6, [2, 9, 16, 23, 24, 30, 37, 44]],
        ];
    }

    public function test_a_rule_whose_next_date_is_past_the_days_ahead_makes_it_once_it_is_reached_and_a_rule_with_no_event_yet_is_ended_by_a_cancel(): void
    {
        [, $as] = $this->admin();
        // A day of the month every month has, so the date two months on is that day.
        $days = 2;
        while ((int) $this->today->addDays($days)->format('j') > 28) {
            $days++;
        }
        $monthly = $this->sessions->event('Never monthly night', [$this->ground->category()], self::elsewhere(), $this->at($days), ['registration' => SessionRegistration::None]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$monthly->public_id.'/repeat', ['recurrence' => ['frequency' => 'monthly', 'interval' => 2, 'byMonthDay' => [(int) $this->today->addDays($days)->format('j')]]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('items', []);
        $yearly = $this->night('Never yearly night');
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$yearly->public_id.'/repeat', ['recurrence' => ['frequency' => 'yearly']], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/sessions/'.$yearly->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('ranges.thisAndFollowing', ['sessions' => 1, 'people' => 0])->assertJsonPath('ranges.allSessions', ['sessions' => 1, 'people' => 0]);

        $this->job();
        $this->assertSame([0, 0], [$this->runCount($monthly), $this->runCount($yearly)], 'Nothing is due yet.');
        // A rule with no session made yet is ended by a cancel of this and following sessions, which settles it.
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$yearly->public_id.'/cancel', ['reason' => 'The season is over.', 'range' => 'thisAndFollowing'], $as)->assertStatus(200);
        $this->assertStringContainsString('UNTIL=', (string) $this->fresh($yearly)->recurrence);

        $this->travelTo(CarbonImmutable::now()->addDays(40));
        $this->job();

        $this->assertSame([$this->today->addDays($days)->addMonths(2)->format('Y-m-d')], array_slice($this->runDays($monthly), 1), 'The date two months on, once within the days ahead.');
        $this->assertSame(0, $this->runCount($yearly));
        $this->assertSame([], [...$this->errorsOf($monthly), ...$this->errorsOf($yearly)], 'Neither is logged, the ended rule passed over.');

        $this->endRun($monthly);
    }

    public function test_a_rule_that_makes_no_event_yet_is_ended_by_a_cancel_of_this_and_following_events_and_the_job_then_logs_nothing(): void
    {
        [, $as] = $this->admin();
        $night = $this->night('Never eight weeks night');
        $this->repeat($night, $as, ['interval' => 8])->assertStatus(201)->assertJsonPath('items', []);
        $this->assertStringNotContainsString('UNTIL=', (string) $this->fresh($night)->recurrence, 'The rule is kept.');

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$night->public_id.'/cancel', ['reason' => 'The season is over.', 'range' => 'thisAndFollowing'], $as)->assertStatus(200);

        $this->assertNotNull($this->fresh($night)->canceled_at);
        $this->assertStringContainsString('UNTIL='.$this->today->addDays(2)->format('Ymd'), (string) $this->fresh($night)->recurrence, 'The rule ends on the event\'s own day.');
        $this->travelTo(CarbonImmutable::now()->addDays(40));
        $this->job();
        $this->assertSame([], $this->errorsOf($night));
        $this->assertSame(0, $this->runCount($night));
    }

    public function test_a_retired_area_or_program_in_the_job_makes_none_and_is_logged(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $inArea = $this->sessions->event('Never retired area night', [$this->ground->category()], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->repeat($inArea, $as)->assertStatus(201);
        $inProgram = $this->sessions->event('Never retired program night', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->repeat($inProgram, $as)->assertStatus(201);
        $this->app->make(AreaFixture::class)->retireStillNamed($area);
        $this->app->make(Programs::class)->retire($this->stored(Program::class)->whereKey($inProgram->program_id)->firstOrFail());

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        $this->job();

        $this->assertSame([4, 4], [$this->runCount($inArea), $this->runCount($inProgram)]);
        $this->assertSame(['unknownReference', 'unknownReference'], array_map(static fn (array $entry): mixed => $entry['context']['code'], [...$this->errorsOf($inArea), ...$this->errorsOf($inProgram)]));

        $this->endRun($inArea);
        $this->endRun($inProgram);
    }

    public function test_one_run_that_fails_leaves_the_others_made_and_is_logged_with_its_run(): void
    {
        [, $as] = $this->admin();
        $broken = $this->night('Never broken night');
        $this->keepRule($broken, 'DTSTART;TZID=Etc/UTC:'.$this->today->addDays(2)->format('Ymd')."T180000\r\nRRULE:FREQ=HOURLY");
        $night = $this->night('Never kept night');
        $this->repeat($night, $as)->assertStatus(201);

        $this->travelTo(CarbonImmutable::now()->addDays(7));
        [$status] = $this->runCommand('mh:scheduling:run-job', ['job' => MakeRecurringSessions::key()]);

        $this->assertNotSame(0, $status, 'The run of the job fails.');
        $this->assertSame(5, $this->runCount($night), 'The other run is made.');
        $failed = $this->errorsOf($broken);
        $this->assertCount(1, $failed);
        $this->assertSame('The events of a recurrence that never ends could not be made', $failed[0]['message']);

        $this->keepRule($broken, null);
        $this->endRun($night);
    }

    public function test_the_jobs_statements_over_five_runs_that_need_nothing_are_those_over_one(): void
    {
        [, $as] = $this->admin();
        $nights = [$this->night('Never counted night 1')];
        $this->repeat($nights[0], $as)->assertStatus(201);
        // Whatever else the database holds is settled first, so both counts see it alike.
        $this->job();
        $one = $this->statementsOfJob();
        foreach (range(2, 5) as $number) {
            $night = $this->night('Never counted night '.$number);
            $this->repeat($night, $as)->assertStatus(201);
            $nights[] = $night;
        }

        $this->assertSame($one, $this->statementsOfJob());

        foreach ($nights as $night) {
            $this->endRun($night);
        }
    }

    /**
     * A published session of an event two days on, in no area.
     *
     * @param  string  $title  Its title.
     */
    private function night(string $title): Session
    {
        return $this->sessions->event($title, [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None]);
    }

    /**
     * Repeat a session weekly through the API, with no end unless one is given.
     *
     * @param  Session|string  $session  The session, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $end  `count` or `until`; none for a recurrence that never ends.
     * @return TestResponse<Response>
     */
    private function repeat(Session|string $session, array $as, array $end = []): TestResponse
    {
        $id = $session instanceof Session ? $session->public_id : $session;

        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$id.'/repeat', ['recurrence' => ['frequency' => 'weekly', ...$end]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value]);
    }

    /**
     * Keep a rule on a session as it is written, past every check, as a rule kept wrong would stand.
     *
     * @param  Session  $session  The session.
     * @param  ?string  $rule  The rule's text; null for none.
     */
    private function keepRule(Session $session, ?string $rule): void
    {
        DB::transaction(function () use ($session, $rule): void {
            $stored = $this->fresh($session);
            $stored->recurrence = $rule;
            $stored->save();
        });
    }

    /**
     * The entries logged at error about a run.
     *
     * @param  Session  $first  The run's first session.
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function errorsOf(Session $first): array
    {
        return array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['sessionId'] ?? null) === $first->public_id));
    }

    /**
     * Run the job as a person runs it by its key.
     */
    private function job(): void
    {
        [$status, $output] = $this->runCommand('mh:scheduling:run-job', ['job' => MakeRecurringSessions::key()]);
        $this->assertSame(0, $status, $output);
    }

    /**
     * How many statements one run of the job sends.
     */
    private function statementsOfJob(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->app->call([new MakeRecurringSessions, 'handle']);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * Cancel every coming session of a run, which ends its rule, so the job passes it over in later tests.
     *
     * @param  Session  $first  The run's first session.
     */
    private function endRun(Session $first): void
    {
        // Signed in afresh, since the clock may have moved past the first sign-in.
        [, $as] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$this->lastOf($first, true)->public_id.'/cancel', ['reason' => 'The test is over.', 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->assertStringContainsString('UNTIL=', (string) $this->fresh($first)->recurrence);
    }

    /**
     * The run's latest session by its start.
     *
     * @param  Session  $first  The run's first session.
     * @param  bool  $live  Whether only a session that is not canceled is taken.
     */
    private function lastOf(Session $first, bool $live = false): Session
    {
        $sessions = $this->stored(Session::class)->where(static function (EloquentBuilder $run) use ($first): void {
            $run->whereKey($first->id)->orWhere('first_of_run_session_id', $first->id);
        })->get()->all();
        $sessions = array_values(array_filter($sessions, static fn (Session $session): bool => ! $live || $session->canceled_at === null));
        usort($sessions, fn (Session $one, Session $other): int => $this->firstStart($one) <=> $this->firstStart($other));

        return $sessions[count($sessions) - 1];
    }

    /**
     * How many sessions the run holds after its first.
     *
     * @param  Session  $first  The run's first session.
     */
    private function runCount(Session $first): int
    {
        return $this->stored(Session::class)->where('first_of_run_session_id', $first->id)->count();
    }

    /**
     * The day of each session of the run, its first first, in the order of their starts.
     *
     * @param  Session  $first  The run's first session.
     * @return list<string>
     */
    private function runDays(Session $first): array
    {
        $starts = DB::table('sessions')
            ->where(static function (QueryBuilder $run) use ($first): void {
                $run->where('sessions.id', $first->id)->orWhere('sessions.first_of_run_session_id', $first->id);
            })
            ->pluck('sessions.starts_at')->all();
        $days = array_map(fn (mixed $start): string => $this->dayOfMoment((string) $start), $starts);
        sort($days);

        return $days;
    }

    /**
     * When a session starts.
     *
     * @param  Session  $session  The session.
     */
    private function firstStart(Session $session): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) DB::table('sessions')->where('id', $session->id)->value('starts_at'));
    }

    /**
     * A day so many days from the day the test started, where the organization is, which in the tests is UTC.
     *
     * @param  int  $days  How many days on.
     */
    private function day(int $days): string
    {
        return $this->today->addDays($days)->format('Y-m-d');
    }

    /**
     * The day of a moment, in UTC.
     *
     * @param  string  $moment  The moment.
     */
    private function dayOfMoment(string $moment): string
    {
        return CarbonImmutable::parse($moment)->utc()->format('Y-m-d');
    }

    /**
     * The standard's code of the weekday so many days from the day the test started.
     *
     * @param  int  $days  How many days on.
     */
    private function weekday(int $days): string
    {
        return strtoupper(substr($this->today->addDays($days)->format('D'), 0, 2));
    }
}
