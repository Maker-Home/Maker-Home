<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeaching;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * What an instructor reads and does on the Teaching page and in Interested in teaching a class
 * (docs/design.md POR-12, EVT-18, CERT-11), with the client faked: the head's link to Your pay, Classes
 * you teach under the practice session and not drawn for a person on no program's list, an open offer under
 * its program with Withdraw, the form's first group with what the person may offer to teach and what they
 * may only apply for, an offer for a program and for a class with each call's body and key, the first date
 * required and a refusal kept on the form, Add date with script off, the page with script off, Pause my
 * teaching and Resume my teaching, a value refused with no call, a press's refusal at the top, and each
 * read refused in its card.
 */
final class TeachingBoardTest extends PortalTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** The listing of programs. */
    private const string PROGRAMS = '/api/v1/programs';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    /**
     * Sign in a person who teaches, with their second factor live.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * Forget what was scripted for the last page and sign the person in again, so a test can draw the
     * page a second time from its own answers.
     */
    private function drawAgain(): void
    {
        $this->api->forgetResponses();
        $this->asANewRequest();
        $this->signInTeaching();
    }

    /**
     * A program as listPrograms answers it to one of its instructors.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  bool  $active  Whether the person is active for it.
     * @param  ?array<string, mixed>  $demand  Its demand; null where the server gives none.
     * @return array<string, mixed>
     */
    private static function program(string $word, string $name, bool $active = true, ?array $demand = null): array
    {
        $program = [
            'id' => A::id($word),
            'etag' => '"r91d85826378750229087405325c230cd"', 'name' => $name, 'description' => "A sample program.\n", 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false,
            'yours' => ['sessionRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => $active], 'instructorApplication' => null, 'mayApply' => false], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];

        return $demand === null ? $program : ['etag' => '"r3acc14127e59323583db0fa91e84229c"', ...$program, 'demand' => $demand];
    }

    /**
     * A program's demand, in numbers.
     *
     * @param  int  $total  How many people want it.
     * @param  bool  $needsTeacher  Whether it needs a teacher.
     * @return array<string, mixed>
     */
    private static function demand(int $total, bool $needsTeacher = true): array
    {
        return [
            'total' => $total, 'requestCount' => $total, 'expiringCount' => 0, 'weekdays' => ['monday' => $total], 'timesOfDay' => ['evening' => $total], 'waitlistCount' => 0,
            'recentSessionCount' => 0, 'recentSessionsWaiting' => 0, 'openOfferCount' => 0, 'needsTeacher' => $needsTeacher, 'unmetDemand' => false,
        ];
    }

    /**
     * A coming class with no instructor, as listSessions answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  string  $programWord  Its program's word.
     * @param  string  $days  When it starts, from now ("+3 days").
     * @return array<string, mixed>
     */
    private function coming(string $word, string $title, string $programWord, string $days): array
    {
        return C::session($word, $title, $this->now->modify($days)->setTime(18, 0), ['program' => ['id' => A::id($programWord), 'etag' => '"r720f057087c5599ade5e7f179d64c706"', 'name' => 'Sample program'], 'instructors' => []]);
    }

    /**
     * An open offer to teach, as the person's list of offers answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $programWord  Its program's word.
     * @param  ?string  $sessionWord  Its class's word; null for an offer for the program.
     * @return array<string, mixed>
     */
    private function offer(string $word, string $programWord, ?string $sessionWord = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r91d85826378750229087405325c230cd"', 'program' => ['id' => A::id($programWord), 'etag' => '"r720f057087c5599ade5e7f179d64c706"', 'name' => 'Sample program'],
            'session' => $sessionWord === null ? null : ['id' => A::id($sessionWord), 'etag' => '"r85b52a62e6708b312574ccf83d7e5be9"', 'title' => 'Sample class', 'startsAt' => $this->now->modify('+3 days')->format(C::MOMENT)],
            'starts' => $sessionWord === null ? [$this->now->modify('+10 days')->format(C::MOMENT)] : [], 'note' => null, 'status' => 'open',
            'createdAt' => $this->now->modify('-1 day')->format(C::MOMENT), 'endedAt' => null,
        ];
    }

    /**
     * Script the page's reads: no class taught, then the programs and the offers.
     *
     * @param  list<array<string, mixed>>  $programs  The programs the person is an instructor of.
     * @param  list<array<string, mixed>>  $offers  Their open offers.
     */
    private function scriptBoard(array $programs, array $offers = []): void
    {
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::practice(CarbonImmutable::now()->modify('-10 minutes'))]));
        $this->api->respond('GET', self::PROGRAMS, 200, A::list($programs));
        $this->api->respond('GET', $this->offersPath(), 200, A::list($offers));
    }

    /**
     * Script the reads of Interested in teaching a class: the coming classes with no instructor, every
     * program, and the person's open offers.
     *
     * @param  list<array<string, mixed>>  $programs  Every program.
     * @param  list<array<string, mixed>>  $coming  The coming classes with no instructor.
     * @param  list<array<string, mixed>>  $offers  Their open offers.
     */
    private function scriptForm(array $programs, array $coming = [], array $offers = []): void
    {
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list($coming));
        $this->api->respond('GET', self::PROGRAMS, 200, A::list($programs));
        $this->api->respond('GET', $this->offersPath(), 200, A::list($offers));
    }

    /**
     * A program as listPrograms answers it to a person not on its list of instructors.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function otherProgram(string $word, string $name): array
    {
        $program = self::program($word, $name);
        $program['yours'] = ['instructor' => null, 'mayApply' => true] + $program['yours'];

        return $program;
    }

    /**
     * The person's offers to teach.
     */
    private function offersPath(): string
    {
        return '/api/v1/people/'.$this->personId.'/teachingOffers';
    }

    /**
     * One card of the page, by its test id.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testid  The card's test id.
     */
    private static function cardOf(TestResponse $page, string $testid): string
    {
        $found = preg_match('#<section[^>]*data-testid="'.$testid.'"[^>]*>(.*?)</section>#s', (string) $page->getContent(), $card);
        self::assertSame(1, $found, 'The card '.$testid.' is drawn.');

        return $card[1];
    }

    public function test_classes_you_teach_stands_under_sessions_you_teach_with_the_practice_session_first_and_reads_the_persons_own(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::program('wood', 'Woodshop basics')]);

        $page = $this->get('/portal/teaching')->assertOk();

        $page->assertSeeInOrder(['data-testid="teachingSessions"', 'data-testid="practiceSession"', 'data-testid="programsYouTeach"'], false);
        $page->assertDontSee('data-testid="needTeacher"', false)->assertDontSee('data-testid="offerToTeach"', false);
        $programs = $this->api->callsTo('GET', self::PROGRAMS)[0]['query'];
        $this->assertSame([$this->personId, '100'], [$programs['instructorId'], (string) $programs['limit']]);
        $offers = $this->api->callsTo('GET', $this->offersPath())[0]['query'];
        $this->assertSame(['open', '100'], [$offers['status'], (string) $offers['limit']]);
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/sessions'), 'The page reads no classes that need a teacher.');
    }

    public function test_the_head_links_a_teacher_to_their_pay(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::program('wood', 'Woodshop basics')]);

        $this->get('/portal/teaching')->assertOk()->assertSee('<a class="btn btn-outline-primary" href="http://localhost/portal/teaching/pay" data-testid="yourPay">Your pay</a>', false);
    }

    public function test_the_page_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $this->assertControlsDisabledNotLeftOut('/portal/teaching', [], function (): void {
            $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
            $this->scriptBoard([self::program('wood', 'Woodshop basics')]);
        });
    }

    public function test_neither_card_is_drawn_for_a_person_on_no_programs_list(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::practice(CarbonImmutable::now()->modify('-10 minutes'))]));
        $this->api->respond('GET', self::PROGRAMS, 200, A::list([]));

        $page = $this->get('/portal/teaching')->assertOk();

        $page->assertSee('data-testid="practiceSession"', false)->assertDontSee('data-testid="programsYouTeach"', false);
        $this->assertCount(0, $this->api->callsTo('GET', $this->offersPath()));
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/sessions'));
    }

    public function test_an_open_offer_stands_under_its_program_with_withdraw_which_withdraws_it(): void
    {
        $this->signInTeaching();
        $this->scriptBoard(
            [self::program('laser', 'Laser cutting'), self::program('weld', 'Welding basics')],
            [$this->offer('programOffer', 'laser'), $this->offer('classOffer', 'laser', 'sooner')],
        );

        $card = self::cardOf($this->get('/portal/teaching')->assertOk(), 'programsYouTeach');

        [$laser, $weld] = array_slice(explode('data-testid="taughtProgram"', $card), 1);
        $this->assertSame(2, substr_count($laser, 'data-testid="openOffer"'));
        $this->assertStringContainsString('You offered: Sample class, '.$this->now->modify('+3 days')->format('D j F'), $laser);
        $this->assertStringContainsString('You offered: '.$this->now->modify('+10 days')->format('D j F, g:i a'), $laser);
        $this->assertStringNotContainsString('data-testid="openOffer"', $weld);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/offers/'.A::id('programOffer').'"', $laser);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/offers/'.A::id('classOffer').'"', $laser);
        $this->assertStringContainsString('Withdraw your offer?', $laser);

        $this->api->respond('DELETE', '/api/v1/teachingOffers/'.A::id('programOffer'), 200, ['etag' => '"r725e977fe0db587b9705f1ca622fddf8"', ...$this->offer('programOffer', 'laser'), 'status' => 'withdrawn', 'endedAt' => $this->now->format(C::MOMENT)]);
        $this->delete('/portal/teaching/offers/'.A::id('programOffer'), ['etag' => self::TAG])->assertStatus(303)->assertRedirect(url('/portal/teaching'));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/teachingOffers/'.A::id('programOffer')));

        $this->drawAgain();
        $this->scriptBoard([self::program('laser', 'Laser cutting')]);
        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="done">Offer withdrawn</div>', false);
    }

    public function test_the_forms_first_group_offers_what_the_person_teaches_and_applies_for_the_rest(): void
    {
        $this->signInTeaching();
        $this->scriptForm(
            [[...self::program('laser', 'Laser cutting'), 'needsMoreInstructors' => true], self::program('lathe', 'Wood lathe', true, self::demand(3)), self::otherProgram('pottery', 'Pottery'), self::otherProgram('alpha', 'Alpha program')],
            [$this->coming('later', 'Laser cutting on Friday', 'laser', '+5 days'), $this->coming('other', 'Pottery for all', 'pottery', '+1 day'), $this->coming('sooner', 'Laser cutting on Monday', 'laser', '+2 days')],
            [$this->offer('classOffer', 'laser', 'later')],
        );

        $form = $this->get('/portal/teaching/applications/new')->assertOk();
        $content = (string) $form->getContent();

        $form->assertSeeInOrder(['<optgroup label="Needs a teacher">', '>Laser cutting<', '>Pottery for all, '.$this->now->modify('+1 day')->format('D j F').'<',
            '>Laser cutting on Monday, '.$this->now->modify('+2 days')->format('D j F').'<', '>Laser cutting on Friday, '.$this->now->modify('+5 days')->format('D j F').' (offered)<',
            '</optgroup>', '<optgroup label="All classes">', '>Alpha program<', '</optgroup>', 'Dates you can teach', 'What you know about it'], false);
        $this->assertStringContainsString('value="offerProgram-'.A::id('laser').'"', $content);
        $this->assertStringContainsString('value="offerClass-'.A::id('sooner').'"', $content);
        $this->assertStringContainsString('value="apply-'.A::id('pottery').'-'.A::id('other').'"', $content);
        $this->assertMatchesRegularExpression('#value="offerClass-'.A::id('later').'"[^>]*\bdisabled#', $content);
        $this->assertStringNotContainsString('Wood lathe', $content, 'A program that does not need more instructors is not in the first group, whatever its demand.');
        $this->assertSame(1, substr_count($content, '>Pottery'), 'Pottery is applied for from its class alone.');
        $this->assertStringContainsString('data-mh-shown-when="pick:offerProgram-'.A::id('laser').'"', $content);
        $sessions = $this->api->callsTo('GET', '/api/v1/sessions')[0]['query'];
        $this->assertSame([$this->now->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')], [$sessions['from'], $sessions['until']]);
        $this->assertContains($sessions['needsTeacher'], ['true', true, '1']);
        $this->assertSame('open', $this->api->callsTo('GET', $this->offersPath())[0]['query']['status']);
    }

    public function test_an_offer_for_a_program_sends_the_dates_given_with_what_you_know_and_the_key(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', $this->offersPath(), 201, $this->offer('made', 'laser'));
        $first = $this->now->modify('+10 days')->setTime(18, 0);
        $third = $this->now->modify('+17 days')->setTime(18, 30);

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerProgram-'.A::id('laser'), 'starts' => [0 => $first->format('Y-m-d\TH:i'), 1 => '', 3 => $third->format('Y-m-d\TH:i')], 'note' => ' Evenings suit me. '])
            ->assertStatus(303)->assertRedirect(url('/portal/teaching'));

        $call = $this->api->callsTo('POST', $this->offersPath())[0];
        $this->assertSame(['programId' => A::id('laser'), 'starts' => [$first->format(C::MOMENT), $third->format(C::MOMENT)], 'note' => 'Evenings suit me.'], $call['body']);
        $this->assertSame(str_repeat('o', 32), $call['headers']['Idempotency-Key']);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/instructorApplications'));
        $this->drawAgain();
        $this->scriptBoard([self::program('laser', 'Laser cutting')]);
        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="done">Offer sent</div>', false);
    }

    public function test_with_script_off_add_date_sends_nothing_and_draws_the_dates_typed_and_one_more(): void
    {
        $this->signInTeaching();
        $first = $this->now->modify('+10 days')->setTime(18, 0)->format('Y-m-d\TH:i');

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerProgram-'.A::id('laser'), 'starts' => [$first], 'mhRepeater' => 'add starts'])
            ->assertRedirect(url('/portal/teaching/applications/new'));

        $this->assertSame([], $this->api->callsTo('POST', $this->offersPath()), 'Add sends nothing.');
        $this->scriptForm([[...self::program('laser', 'Laser cutting'), 'needsMoreInstructors' => true]]);
        $form = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/portal/teaching/applications/new')->assertOk()->getContent());
        $this->assertSame(2, substr_count($form, 'type="datetime-local"'), 'The date typed, and one more.');
        $this->assertMatchesRegularExpression('#name="starts\[0\]"\s+value="'.$first.'"#', $form);
        $this->assertMatchesRegularExpression('#value="offerProgram-'.A::id('laser').'"[^>]*\bselected#', $form);
    }

    public function test_an_offer_for_a_class_asks_no_date_and_sends_the_class_with_what_you_know(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', $this->offersPath(), 201, $this->offer('made', 'laser', 'sooner'));

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('c', 32), 'pick' => 'offerClass-'.A::id('sooner'), 'starts' => [''], 'note' => 'I teach it often.'])
            ->assertStatus(303)->assertRedirect(url('/portal/teaching'));

        $call = $this->api->callsTo('POST', $this->offersPath())[0];
        $this->assertSame(['sessionId' => A::id('sooner'), 'note' => 'I teach it often.'], $call['body']);
        $this->assertSame(str_repeat('c', 32), $call['headers']['Idempotency-Key']);
    }

    public function test_the_first_date_is_required_with_no_call_and_a_refusal_comes_back_on_the_form_with_what_was_typed(): void
    {
        $this->signInTeaching();
        $back = url('/portal/teaching/applications/new');
        $laser = [[...self::program('laser', 'Laser cutting'), 'needsMoreInstructors' => true]];

        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerProgram-'.A::id('laser'), 'starts' => ['', ''], 'note' => 'Weekends.'])->assertRedirect($back);
        $this->assertCount(0, $this->api->callsTo('POST', $this->offersPath()));
        $this->scriptForm($laser);
        $this->get('/portal/teaching/applications/new')->assertOk()->assertSeeText('Give a date and a time you can teach.');

        $typed = $this->now->modify('+400 days')->setTime(18, 0)->format('Y-m-d\TH:i');
        $this->api->respond('POST', $this->offersPath(), 400, A::refusal('invalidArgument', 'A date is more than a year ahead.', ['starts.0' => 'Give a date within a year.']));
        $this->post('/portal/teaching/applications', ['idempotencyKey' => str_repeat('o', 32), 'pick' => 'offerProgram-'.A::id('laser'), 'starts' => [$typed, ''], 'note' => 'Weekends.'])->assertRedirect($back);
        $this->scriptForm($laser);

        $form = $this->get('/portal/teaching/applications/new')->assertOk();
        $form->assertSeeText('A date is more than a year ahead.')->assertSeeText('Give a date within a year.');
        $form->assertSee('value="'.$typed.'"', false)->assertSee('>Weekends.</textarea>', false);
    }

    public function test_every_control_works_with_script_off(): void
    {
        $this->signInTeaching();
        $this->scriptBoard(
            [self::program('laser', 'Laser cutting'), self::program('weld', 'Welding basics', false)],
            [$this->offer('programOffer', 'laser')],
        );

        $content = (string) $this->get('/portal/teaching')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="withdrawOffer'.A::id('programOffer').'".*?action="http://localhost/portal/teaching/offers/'.A::id('programOffer').'" data-mh-target="'.ShowTeaching::BOARD.'" >.*?name="_method" value="DELETE"#s', $content);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/teaching/programs/'.A::id('laser').'/instructor" data-mh-target="'.ShowTeaching::BOARD.'">.*?name="_method" value="PATCH">\s*<input type="hidden" name="active" value="0">\s*<button type="submit"[^>]*>Pause my teaching</button>#s', $content);
        $this->assertMatchesRegularExpression('#action="http://localhost/portal/teaching/programs/'.A::id('weld').'/instructor" data-mh-target="'.ShowTeaching::BOARD.'">.*?name="active" value="1">\s*<button type="submit"[^>]*>Resume my teaching</button>#s', $content);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/programs/'.A::id('laser').'/text" data-mh-modal data-mh-target="'.ShowTeaching::BOARD.'" data-testid="editTaughtProgram">Edit the class</a>', $content);
    }

    public function test_classes_you_teach_says_teaching_or_paused_and_each_press_calls_for_the_person_and_says_so(): void
    {
        $this->signInTeaching();
        $this->scriptBoard([self::program('laser', 'Laser cutting'), self::program('weld', 'Welding basics', false)]);

        $card = self::cardOf($this->get('/portal/teaching')->assertOk(), 'programsYouTeach');
        $this->assertMatchesRegularExpression('#Laser cutting</a>\s*<span class="badge bg-success-lt" data-testid="programActive">Teaching</span>.*Welding basics</a>\s*<span class="badge bg-secondary-lt" data-testid="programNotActive">Paused</span>#s', $card);

        $path = '/api/v1/programs/'.A::id('laser').'/instructors/'.$this->personId;
        $this->api->respond('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => false]);
        $this->patch('/portal/teaching/programs/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'])->assertStatus(303)->assertRedirect(url('/portal/teaching'));
        $this->assertSame(['active' => false], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->drawAgain();
        $this->scriptBoard([self::program('laser', 'Laser cutting', false)]);
        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="done">Status saved</div>', false);

        $this->api->respond('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => true]);
        $this->patch('/portal/teaching/programs/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '1'])->assertStatus(303);
        $this->assertSame(['active' => true], $this->api->callsTo('PATCH', $path)[1]['body']);
        $this->drawAgain();
        $this->scriptBoard([self::program('laser', 'Laser cutting')]);
        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="done">Status saved</div>', false);
    }

    public function test_pause_my_teaching_acts_in_place_redrawing_the_instructors_card_and_saying_so(): void
    {
        $this->signInTeaching();
        $path = '/api/v1/programs/'.A::id('laser').'/instructors/'.$this->personId;
        $this->api->respond('PATCH', $path, 200, ['etag' => '"r79e8b72e49052074a9bd28de65115fcf"', 'person' => A::personSummary('signedIn', 'Sample Member'), 'active' => false]);

        $this->call('PATCH', '/portal/teaching/programs/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'], [], [], InPlace::pressed(ShowTeaching::BOARD, url('/portal/teaching')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/teaching'));
        $this->drawAgain();
        $this->scriptBoard([self::program('laser', 'Laser cutting', false)]);
        $html = (string) $this->get('/portal/teaching', InPlace::read(ShowTeaching::BOARD))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#Laser cutting</a>\s*<span class="badge bg-secondary-lt" data-testid="programNotActive">Paused</span>.*?>Resume my teaching</button>#s', InPlace::part($html, 'teachingBoard'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Status saved</div>', $html);
    }

    public function test_a_mark_with_another_value_is_refused_with_no_call_and_a_refusal_of_a_press_is_drawn_over_the_cards(): void
    {
        $this->signInTeaching();
        $path = '/api/v1/programs/'.A::id('laser').'/instructors/'.$this->personId;

        $this->patch('/portal/teaching/programs/'.A::id('laser').'/instructor', ['etag' => '', 'active' => 'yes'])->assertRedirect(url('/portal/teaching'));
        $this->assertCount(0, $this->api->callsTo('PATCH', $path));
        $this->scriptBoard([self::program('laser', 'Laser cutting')]);
        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="pressRefused"', false)->assertSeeText('Choose whether you are teaching or paused.');

        $this->drawAgain();
        $this->api->respond('PATCH', $path, 404, A::refusal('notFound', 'You are not an instructor of this program.'));
        $this->patch('/portal/teaching/programs/'.A::id('laser').'/instructor', ['etag' => '', 'active' => '0'])->assertRedirect(url('/portal/teaching'));
        $this->scriptBoard([self::program('laser', 'Laser cutting')]);
        $page = $this->get('/portal/teaching')->assertOk();
        $page->assertSeeInOrder(['data-testid="teachingSessions"', 'data-testid="pressRefused"', 'You are not an instructor of this program.', 'data-testid="programsYouTeach"'], false);
    }

    public function test_each_read_refused_is_shown_in_its_card(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', self::PROGRAMS, 503, A::refusal('unavailable', 'Your programs could not be read. Try again in a minute.'));
        $page = $this->get('/portal/teaching')->assertOk();
        $this->assertStringContainsString('Your programs could not be read.', self::cardOf($page, 'programsYouTeach'));

        $this->drawAgain();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', self::PROGRAMS, 200, A::list([self::program('laser', 'Laser cutting')]));
        $this->api->respond('GET', $this->offersPath(), 503, A::refusal('unavailable', 'Your offers could not be read. Try again in a minute.'));
        $card = self::cardOf($this->get('/portal/teaching')->assertOk(), 'programsYouTeach');
        $this->assertStringContainsString('Your offers could not be read.', $card);
        $this->assertStringContainsString('Laser cutting', $card);
    }
}
