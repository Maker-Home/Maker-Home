<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * Schedule a session on the member's side (docs/design.md EVT-11, POR-12, EVT-25), with the client faked:
 * the Teaching page's Schedule a session for a person who may schedule; the form, with the
 * end typed or worked out by the program; Schedule, which lands on the roster that says so once; a double
 * booking warned of with Schedule anyway; a refusal at its field; and a second factor not live, which
 * leads to giving it again.
 */
final class ScheduleSessionTest extends PortalTestCase
{
    /** The form's address. */
    private const string FORM = 'http://localhost/portal/teaching/sessions/new';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id('made').'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(12, 0));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id('made').'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    /**
     * Sign a person in, whose read of who is calling says whether they teach and whether they may
     * schedule a class, and whose form reads two programs, one with a length and one without, and two areas.
     *
     * @param  bool  $schedules  Whether they may schedule a class.
     * @param  bool  $teaching  Whether they teach a class that counts now.
     * @param  bool  $withPrograms  Whether the form reads the two programs and the areas; false for none.
     */
    private function signInScheduling(bool $schedules = true, bool $teaching = false, bool $withPrograms = true): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching, 'schedulesSessions' => $schedules] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionScheduling', 200, ! $withPrograms ? ['etag' => '"r4caf87ccb67fe7739f1c6972de77d990"', 'programs' => [], 'areas' => []] : [
            'etag' => '"r9230e9f62cd3fcbdd8c2550e5ac010ca"',
            'programs' => [
                ['id' => A::id('laser'), 'etag' => '"rd7342b4c827144f1066490300f03de5e"', 'name' => 'Laser cutting', 'lengthSeconds' => 10800],
                ['id' => A::id('weld'), 'etag' => '"refe0448ea69f4c18bcd6f1c5731b48c6"', 'name' => 'Welding', 'lengthSeconds' => null],
            ],
            'areas' => [['id' => A::id('shop'), 'etag' => '"rcbbf97f0c628343e570e20c314730e95"', 'name' => 'Wood shop'], ['id' => A::id('lab'), 'etag' => '"ra35e39983c2dcfd2162e496e3e42db12"', 'name' => 'Laser lab']],
        ]);
    }

    /**
     * What the form sends for a class tomorrow evening in the laser lab.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function sent(array $fields = []): array
    {
        return ['idempotencyKey' => str_repeat('c', 32), 'programId' => A::id('laser'), 'date' => CarbonImmutable::now('UTC')->addDay()->format('Y-m-d'), 'startTime' => '18:00', 'areas' => [['areaId' => A::id('lab'), 'startsAt' => '', 'endsAt' => '']], ...$fields];
    }

    public function test_teaching_offers_schedule_a_session_to_a_person_who_may_schedule_one(): void
    {
        $this->signInScheduling();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $page->assertSee('href="'.self::FORM.'" data-mh-modal data-mh-page data-testid="scheduleSession"', false)->assertSeeText('Schedule a session');
    }

    public function test_teaching_offers_no_schedule_a_session_to_a_person_who_may_not(): void
    {
        $this->signInScheduling(false, true);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $this->get('/portal/teaching')->assertOk()->assertDontSee('data-testid="scheduleSession"', false);
    }

    public function test_the_form_draws_the_programs_and_areas_and_the_end_worked_out_or_typed_by_the_program(): void
    {
        $this->signInScheduling();

        $page = $this->get('/portal/teaching/sessions/new');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Schedule a session', 'Program', 'Laser cutting', 'Welding', 'Date', 'Start time', 'End time', '3 hours after the start', 'Areas', 'Wood shop', 'Laser lab', 'Schedule']);
        $page->assertSee('data-testid="endShown"', false)->assertDontSee('name="endTime"', false)->assertDontSee('data-testid="scheduleAnyway"', false);

        $this->get('/portal/teaching/sessions/new?programId='.A::id('weld'))->assertOk()->assertSee('name="endTime"', false)->assertDontSee('data-testid="endShown"', false);
    }

    public function test_schedule_sends_the_start_and_the_areas_and_lands_on_the_roster_which_says_so_once(): void
    {
        $this->signInScheduling();
        $class = C::session('made', 'Laser cutting', CarbonImmutable::now('UTC')->addDay()->setTime(18, 0), ['priceFor' => 'member']);
        $this->api->respond('POST', '/api/v1/programs/'.A::id('laser').'/sessions', 201, $class);

        $day = CarbonImmutable::now('UTC')->addDay();
        $twoAreas = ['areas' => [
            ['areaId' => A::id('shop'), 'startsAt' => $day->format('Y-m-d').'T18:00', 'endsAt' => $day->format('Y-m-d').'T19:00'],
            ['areaId' => A::id('lab'), 'startsAt' => '', 'endsAt' => ''],
        ]];
        $this->from(self::FORM)->post('/portal/teaching/sessions', self::sent($twoAreas))->assertRedirect('http://localhost/portal/teaching/'.A::id('made'));

        $call = $this->api->callsTo('POST', '/api/v1/programs/'.A::id('laser').'/sessions')[0];
        $this->assertSame(['startsAt' => $day->setTime(18, 0)->format('Y-m-d\TH:i:s\Z'), 'place' => ['type' => 'area'], 'areas' => [
            ['areaId' => A::id('shop'), 'startsAt' => $day->setTime(18, 0)->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $day->setTime(19, 0)->format('Y-m-d\TH:i:s\Z')],
            ['areaId' => A::id('lab')],
        ]], $call['body'], 'Held in areas, each area with its part, the second for the whole class.');
        $this->assertSame(str_repeat('c', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('made'), 200, $class);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('made').'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('made').'/checkIns', 200, A::list([]));
        $this->get('/portal/teaching/'.A::id('made'))->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Class scheduled');
        $this->get('/portal/teaching/'.A::id('made'))->assertOk()->assertDontSeeText('Class scheduled');
    }

    public function test_schedule_saved_in_the_modal_over_teaching_goes_on_to_the_new_classs_roster(): void
    {
        $this->signInScheduling();
        $this->api->respond('POST', '/api/v1/programs/'.A::id('laser').'/sessions', 201, C::session('made', 'Laser cutting', CarbonImmutable::now('UTC')->addDay()->setTime(18, 0), ['priceFor' => 'member']));

        $this->call('POST', '/portal/teaching/sessions', self::sent(), [], [], InPlace::fromModal('http://localhost/portal/teaching'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/teaching/'.A::id('made'));
    }

    public function test_a_program_without_a_length_sends_the_end_typed(): void
    {
        $this->signInScheduling();
        $this->api->respond('POST', '/api/v1/programs/'.A::id('weld').'/sessions', 201, C::session('weld', 'Welding', CarbonImmutable::now('UTC')->addDay()->setTime(18, 0), ['priceFor' => 'member']));

        $this->from(self::FORM)->post('/portal/teaching/sessions', self::sent(['programId' => A::id('weld'), 'endTime' => '20:30']))->assertRedirect();

        $this->assertSame(CarbonImmutable::now('UTC')->addDay()->setTime(20, 30)->format('Y-m-d\TH:i:s\Z'), $this->api->callsTo('POST', '/api/v1/programs/'.A::id('weld').'/sessions')[0]['body']['endsAt'] ?? null);
    }

    public function test_a_double_booking_is_warned_of_with_what_was_typed_and_schedule_anyway_allows_it(): void
    {
        $this->signInScheduling();
        $this->api->respond('POST', '/api/v1/programs/'.A::id('laser').'/sessions', 409, A::refusal('areaClash', 'Laser lab is held then by Open night, from 6:00 pm to 9:00 pm.', ['areas' => 'Laser lab is held then by Open night, from 6:00 pm to 9:00 pm.']));
        $this->api->respond('POST', '/api/v1/programs/'.A::id('laser').'/sessions', 201, C::session('made', 'Laser cutting', CarbonImmutable::now('UTC')->addDay()->setTime(18, 0), ['priceFor' => 'member']));

        $this->from(self::FORM)->post('/portal/teaching/sessions', self::sent())->assertRedirect(self::FORM);
        $page = $this->get(self::FORM)->assertOk();

        $page->assertSee('data-testid="doubleBooking"', false)->assertSeeText('Laser lab is held then by Open night, from 6:00 pm to 9:00 pm.');
        $page->assertSee('data-testid="scheduleAnyway"', false)->assertSeeText('Schedule anyway')->assertSee('value="18:00"', false);
        $page->assertSee('<option value="'.A::id('lab').'" selected', false)->assertSeeTextInOrder(['End time', '9:00 pm']);

        $this->from(self::FORM)->post('/portal/teaching/sessions', self::sent(['allowDoubleBooking' => '1']))->assertRedirect('http://localhost/portal/teaching/'.A::id('made'));
        $this->assertTrue($this->api->callsTo('POST', '/api/v1/programs/'.A::id('laser').'/sessions')[1]['body']['allowDoubleBooking'] ?? null);
    }

    public function test_another_refusal_is_shown_in_the_servers_words_at_its_field(): void
    {
        $this->signInScheduling();
        $this->api->respond('POST', '/api/v1/programs/'.A::id('laser').'/sessions', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['startsAt' => 'The start time must be in the future.']));

        $this->from(self::FORM)->post('/portal/teaching/sessions', self::sent())->assertRedirect(self::FORM);

        $this->get(self::FORM)->assertOk()->assertSee('data-testid="refusal"', false)->assertSeeTextInOrder(['Start time', 'The start time must be in the future.'])
            ->assertDontSee('data-testid="scheduleAnyway"', false);
    }

    public function test_schedule_refused_for_the_second_factor_goes_back_to_the_form_with_the_dialog(): void
    {
        $this->signInScheduling();
        $this->api->respond('POST', '/api/v1/programs/'.A::id('laser').'/sessions', 403, A::refusal('secondFactorNeeded', 'Verify with your second factor to schedule a class of a program you teach.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $this->from(self::FORM)->post('/portal/teaching/sessions', self::sent())->assertRedirect(self::FORM);

        $this->assertIsArray(session(Reauthentications::DIALOG_KEY), 'The form draws the dialog.');
    }

    public function test_with_no_program_the_form_says_so_and_asks_nothing(): void
    {
        $this->signInScheduling(withPrograms: false);

        $this->get('/portal/teaching/sessions/new')->assertOk()->assertSee('data-testid="noProgramToSchedule"', false)->assertSeeText('No programs to teach')->assertDontSee('data-testid="scheduleClassForm"', false);
    }
}
