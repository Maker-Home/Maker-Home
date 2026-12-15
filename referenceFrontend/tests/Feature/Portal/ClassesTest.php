<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Controllers\Portal\Classes\ShowProgram;
use App\Http\Middleware\RespondToModal;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * A person asks for a class, on the member's side (docs/design.md EVT-17, POR-8), with the client faked:
 * the menu's entry; the page of classes with a program in each state of its line and with none, grouped
 * by category with its views, its search and its chips, and its one link to teaching; the side's
 * two cards with requests and with none; a program's page in each of its four sides; asking, with the days
 * and times sent as ticked and with none; withdrawing from each page; the form of a suggestion and its
 * call; a refusal on its form; the three sentences said once; and each press acting in place.
 */
final class ClassesTest extends PortalTestCase
{
    /** The programs of the page, at the API. */
    private const string PROGRAMS = '/api/v1/programs';

    /** Now, for every test: noon of today. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
    }

    /**
     * The person's requests, at the API.
     */
    private function requestsPath(): string
    {
        return '/api/v1/people/'.$this->personId.'/sessionRequests';
    }

    /**
     * A program as the server answers it to a person who can come to it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function program(string $word, string $name, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"ra3bf401e6aa071788ac791516b1a43c4"',
            'name' => $name,
            'description' => "How to use the sample machine safely.\nBring closed shoes.",
            'pricingLevels' => PricingLevelAnswers::one(['amount' => 0, 'currency' => 'USD'], ['amount' => 4000, 'currency' => 'USD'], null),
            'lengthSeconds' => 7200,
            'seats' => 6,
            'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [
                ['fromAge' => 0, 'untilAge' => 16, 'line' => 'notAtAll'],
                ['fromAge' => 16, 'untilAge' => null, 'line' => 'alone'],
            ]],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'sessionReviewPictures' => [], 'grantedCertifications' => [],
            'refreshedCertifications' => [],
            'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false,
            'yours' => self::yours(),
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
            ...$fields,
        ];
    }

    /**
     * What a program says to the person reading it.
     *
     * @param  ?array<string, mixed>  $request  Their open request; null for none.
     * @param  bool  $may  Whether they may ask now.
     * @param  ?array{code: string, words: string}  $missing  What stops them; null for nothing.
     * @return array<string, mixed>
     */
    private static function yours(?array $request = null, bool $may = true, ?array $missing = null): array
    {
        return ['sessionRequest' => $request, 'mayRequest' => $may, 'missing' => $missing, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => false];
    }

    /**
     * An open request as the server answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  ?array{id: string, name: string}  $program  The program it asks for; null for a suggestion.
     * @param  list<string>  $weekdays  The days that suit.
     * @param  list<string>  $times  The times that suit.
     * @return array<string, mixed>
     */
    private static function request(string $word, ?array $program, array $weekdays = [], array $times = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"ra3bf401e6aa071788ac791516b1a43c4"',
            'program' => $program,
            'suggestion' => $program === null ? ['name' => 'Sample suggested class', 'description' => 'Something new.', 'area' => null] : null,
            'weekdays' => $weekdays,
            'timesOfDay' => $times,
            'status' => 'open',
            'session' => null,
            'createdAt' => A::MOMENT,
            'endedAt' => null,
            'messageCount' => 0,
            'mayMessage' => false,
        ];
    }

    /**
     * An open suggestion that names the wood shop, as the server answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  int  $messages  How many messages its thread holds.
     * @param  bool  $mayMessage  Whether the person may write now: false where the area has no steward.
     * @return array<string, mixed>
     */
    private static function suggestionInArea(string $word, int $messages, bool $mayMessage = true): array
    {
        return ['etag' => '"ra7dbab68441c223164f8fe3ddd0dfc6b"', ...self::request($word, null), 'suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'area' => ['id' => A::id('wood'), 'etag' => '"rf371eb1b77066eaae54a8f29a4c8ff01"', 'name' => 'Wood shop']], 'messageCount' => $messages, 'mayMessage' => $mayMessage];
    }

    /**
     * A message of a suggestion's thread, as the server answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $writer  Who wrote it.
     * @param  string  $as  What they wrote as.
     * @param  string  $text  Its words.
     * @return array<string, mixed>
     */
    private static function suggestionMessage(string $word, array $writer, string $as, string $text): array
    {
        return ['id' => A::id($word), 'etag' => '"ra3bf401e6aa071788ac791516b1a43c4"', 'sessionRequestId' => A::id('inArea'), 'writtenBy' => $writer, 'writtenByIntegrationKey' => null, 'writtenAs' => $as, 'text' => $text, 'createdAt' => A::MOMENT];
    }

    /**
     * Script the areas a suggestion may name.
     */
    private function scriptAreas(): void
    {
        $this->api->respond('GET', '/api/v1/sessionAreas', 200, A::list([
            ['id' => A::id('wood'), 'etag' => '"rf371eb1b77066eaae54a8f29a4c8ff01"', 'name' => 'Wood shop'],
            ['id' => A::id('metal'), 'etag' => '"rf371eb1b77066eaae54a8f29a4c8ff02"', 'name' => 'Metal shop'],
        ]));
    }

    /**
     * The class coming of a program, tomorrow evening.
     *
     * @return array<string, mixed>
     */
    private function nextClass(): array
    {
        return ['id' => A::id('nextClass'), 'etag' => '"rea43859ee02d5f184d3765dc3c5aaf7e"', 'title' => 'Laser basics', 'startsAt' => $this->now->addDay()->setTime(18, 0)->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Script the page of classes: these programs, and these open requests.
     *
     * @param  list<array<string, mixed>>  $programs  The programs.
     * @param  list<array<string, mixed>>  $requests  The person's open requests.
     */
    private function scriptList(array $programs, array $requests = []): void
    {
        $this->api->respond('GET', self::PROGRAMS, 200, A::list($programs));
        $this->api->respond('GET', $this->requestsPath(), 200, A::list($requests));
    }

    /**
     * Script a program's page.
     *
     * @param  array<string, mixed>  $program  The program.
     */
    private function scriptProgram(array $program): void
    {
        $this->api->respond('GET', self::PROGRAMS.'/'.$program['id'], 200, $program);
    }

    public function test_the_menu_offers_classes_to_every_person_signed_in(): void
    {
        $this->signInAsMember();
        $this->scriptList([]);

        $page = $this->get('/portal/classes');

        self::assertPortalPage($page);
        $page->assertSee('href="'.url('/portal/classes').'"', false)->assertSeeText('Classes');
        $this->assertMatchesRegularExpression('#<a[^>]*href="'.preg_quote(url('/portal/classes'), '#').'"[^>]*aria-current="page"#', (string) $page->getContent());
    }

    public function test_the_list_draws_each_program_with_its_line_and_its_button(): void
    {
        $this->signInAsMember();
        $this->scriptList([
            self::program('coming', 'Laser basics', ['nextSession' => $this->nextClass(), 'yours' => self::yours(null, false, ['code' => 'sessionScheduled', 'words' => 'A class is coming. Register for it.']), 'categories' => [['id' => A::id('cat'), 'etag' => '"rf8796d6050ef8932af4f772b1d16c744"', 'name' => 'Laser']]]),
            self::program('asked', 'Lathe basics', ['yours' => self::yours(self::request('mine', ['id' => A::id('asked'), 'etag' => '"ra6bd2547bb49adb5ee3a08e9edff1a2f"', 'name' => 'Lathe basics']), false)]),
            self::program('quiet', 'Welding basics'),
        ], [self::request('mine', ['id' => A::id('asked'), 'etag' => '"ra6bd2547bb49adb5ee3a08e9edff1a2f"', 'name' => 'Lathe basics'])]);

        $page = $this->get('/portal/classes');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder([
            'Laser', '1 class', 'Laser', 'Laser basics', 'Ages 16 and up', 'Next class '.$this->now->addDay()->format('D j F'), 'Details',
            'Other classes', '2 classes', 'Class', 'Lathe basics', 'You\'re interested', 'Details',
            'Class', 'Welding basics', 'Nothing scheduled', 'I\'m interested!',
        ]);
        $html = (string) $page->getContent();
        $this->assertSame(3, substr_count($html, 'data-testid="program"'));
        $this->assertStringContainsString('href="'.url('/portal/classes/'.A::id('coming')).'" data-mh-modal data-mh-target="'.ShowClasses::LISTS.'" data-testid="program"', $html);
        $page->assertSee('<span class="mh-seats" data-testid="programLine">', false)
            ->assertSee('<span class="mh-seats mh-seats--few" data-testid="programLine">You&#039;re interested</span>', false)
            ->assertSee('<span class="mh-seats mh-seats--none" data-testid="programLine">Nothing scheduled</span>', false);
        $this->assertSame(['type' => 'class'], $this->api->callsTo('GET', self::PROGRAMS)[0]['query']);
        $this->assertSame(['status' => 'open'], $this->api->callsTo('GET', $this->requestsPath())[0]['query']);
    }

    public function test_the_head_leads_to_teaching_and_the_page_holds_nothing_of_teaching(): void
    {
        $this->signInAsMember();
        $this->scriptList([self::program('quiet', 'Welding basics', ['needsMoreInstructors' => true])]);

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSee('href="'.url('/portal/teaching').'" data-testid="interestedInTeaching">Interested in teaching</a>', false);
        foreach (['teachingBoard', 'teachingApplications', 'teachingHeading', 'aboutTeaching', 'needTeacher', 'yourPay', 'scheduleSession'] as $teaching) {
            $page->assertDontSee($teaching, false);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/instructorApplications'), 'The page reads nothing of teaching.');
    }

    public function test_the_programs_are_grouped_by_category_a_to_z_a_program_under_each_it_names_and_other_classes_last(): void
    {
        $this->signInAsMember();
        $wood = ['id' => A::id('wood'), 'etag' => '"rf8796d6050ef8932af4f772b1d16c744"', 'name' => 'Woodshop'];
        $laser = ['id' => A::id('laser'), 'etag' => '"rf8796d6050ef8932af4f772b1d16c745"', 'name' => 'cutting tools'];
        $this->scriptList([
            self::program('quiet', 'Casting basics'),
            self::program('both', 'Engraving wood', ['categories' => [$wood, $laser]]),
            self::program('soon', 'Laser basics', ['nextSession' => $this->nextClass(), 'categories' => [$laser]]),
        ]);

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeTextInOrder(['cutting tools', '2 classes', 'Engraving wood', 'Laser basics', 'Woodshop', '1 class', 'Engraving wood', 'Other classes', '1 class', 'Casting basics']);
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="classesGroup"'));
        $page->assertSee('href="'.url('/portal/classes?group='.A::id('laser')).'"', false)
            ->assertSee('href="'.url('/portal/classes?group=other').'"', false)
            ->assertSee('href="'.url('/portal/classes?view=coming').'" data-mh-target="'.ShowClasses::CATALOG.'"', false)
            ->assertSee('data-mh-target="'.ShowClasses::CATALOG.'"', false);
    }

    public function test_coming_up_a_chip_and_the_search_each_keep_what_the_address_says_and_the_search_goes_to_the_server(): void
    {
        $this->signInAsMember();
        $laser = ['id' => A::id('laser'), 'etag' => '"rf8796d6050ef8932af4f772b1d16c745"', 'name' => 'Cutting tools'];
        $programs = [
            self::program('quiet', 'Laser engraving', ['categories' => [$laser]]),
            self::program('soon', 'Laser basics', ['nextSession' => $this->nextClass(), 'categories' => [$laser]]),
            self::program('other', 'Lasers in casting'),
        ];
        $this->scriptList($programs);

        $page = $this->get('/portal/classes?view=coming&search=laser&group='.A::id('laser'))->assertOk();

        $page->assertSeeText('Laser basics')->assertDontSeeText('Laser engraving')->assertDontSeeText('Lasers in casting');
        $page->assertSee('name="view" value="coming"', false)->assertSee('name="group" value="'.A::id('laser').'"', false)->assertSee('value="laser"', false);
        $this->assertSame(['search' => 'laser', 'type' => 'class'], $this->api->callsTo('GET', self::PROGRAMS)[0]['query']);
    }

    public function test_a_search_that_finds_nothing_says_so_with_show_all_classes(): void
    {
        $this->signInAsMember();
        $this->scriptList([]);

        $this->get('/portal/classes?search=nothing')->assertOk()
            ->assertSee('data-testid="classesEmpty"', false)->assertSeeText('No results.')
            ->assertSee('href="'.url('/portal/classes').'" data-mh-target="'.ShowClasses::CATALOG.'" data-testid="classesShowAll"', false);
    }

    public function test_the_list_reads_every_page_of_programs(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::PROGRAMS, 200, A::list([self::program('first', 'Laser basics')], 'nextPage'));
        $this->api->respond('GET', self::PROGRAMS, 200, A::list([self::program('second', 'Lathe basics')]));
        $this->api->respond('GET', $this->requestsPath(), 200, A::list([]));

        $this->get('/portal/classes')->assertOk()->assertSeeTextInOrder(['Laser basics', 'Lathe basics']);

        $this->assertSame(['type' => 'class', 'cursor' => 'nextPage'], $this->api->callsTo('GET', self::PROGRAMS)[1]['query']);
    }

    public function test_with_no_program_and_no_request_the_page_says_so(): void
    {
        $this->signInAsMember();
        $this->scriptList([]);

        $page = $this->get('/portal/classes');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="noClasses"', false)->assertSeeText('No classes to show')
            ->assertSee('data-testid="noSessionRequests"', false)->assertSeeText('Nothing yet')
            ->assertSee('href="'.url('/portal/classes/suggest').'" data-mh-modal data-mh-target="'.ShowClasses::LISTS.'" data-testid="suggestClassOpen">Suggest a class</a>', false);
    }

    public function test_your_requests_lists_each_open_request_with_its_days_and_times_and_withdraw(): void
    {
        $this->signInAsMember();
        $this->scriptList([], [
            self::request('forProgram', ['id' => A::id('lathe'), 'etag' => '"r49be594907a5d45d5d55ae835ee9632e"', 'name' => 'Lathe basics'], ['saturday', 'monday'], ['evening']),
            self::request('suggested', null),
        ]);

        $page = $this->get('/portal/classes');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['You\'re interested in', 'Lathe basics', 'Monday, Saturday · Evening', 'Not interested', 'Remove your interest in Lathe basics?', 'Sample suggested class', 'Any day · Any time', 'Not interested', 'Suggest a class']);
        $page->assertSee('action="'.url('/portal/classes/requests/'.A::id('forProgram')).'"', false)->assertSee('name="_method" value="DELETE"', false);
        $page->assertDontSee('data-testid="noSessionRequests"', false);
    }

    public function test_a_program_page_offers_the_form_where_the_person_may_ask(): void
    {
        $this->signInAsMember();
        $this->scriptProgram(self::program('quiet', 'Welding basics'));

        $page = $this->get('/portal/classes/'.A::id('quiet'));

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Class', 'Welding basics', 'How to use the sample machine safely.', 'Bring closed shoes.',
            'Length', '2 hours', 'Member price', 'Free', 'Price', '$40.00', 'Who can come', 'Ages 16 and up',
            'I\'m interested!', 'Days that suit you', 'Monday', 'Sunday', 'Times that suit you', 'Morning', 'Afternoon', 'Evening', 'Send',
            'You will be told first if it is scheduled.']);
        $page->assertSee('action="'.url('/portal/classes/'.A::id('quiet').'/requests').'" data-testid="programAskForm" data-mh-target="'.ShowProgram::SIDE.'"', false)
            ->assertSee('data-mh-modal-stays', false)
            ->assertSee('href="'.url('/portal/classes').'" data-mh-modal-close', false)
            ->assertDontSeeText('Next class');
        $this->assertSame(7, substr_count((string) $page->getContent(), 'name="weekdays[]"'));
        $this->assertSame(3, substr_count((string) $page->getContent(), 'name="timesOfDay[]"'));
    }

    public function test_a_program_page_says_what_the_person_asked_with_withdraw(): void
    {
        $this->signInAsMember();
        $this->scriptProgram(self::program('asked', 'Lathe basics', ['yours' => self::yours(self::request('mine', ['id' => A::id('asked'), 'etag' => '"ra6bd2547bb49adb5ee3a08e9edff1a2f"', 'name' => 'Lathe basics'], ['tuesday'], ['morning', 'evening']), false)]));

        $page = $this->get('/portal/classes/'.A::id('asked'));

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['I\'m interested!', 'You\'re interested', 'Tuesday · Morning, Evening', 'Not interested', 'Remove your interest in Lathe basics?']);
        $page->assertSee('action="'.url('/portal/classes/requests/'.A::id('mine')).'"', false)
            ->assertSee('name="programId" value="'.A::id('asked').'"', false)
            ->assertDontSee('data-testid="programAskForm"', false);
    }

    public function test_a_program_page_with_a_class_coming_leads_to_it(): void
    {
        $this->signInAsMember();
        $this->scriptProgram(self::program('coming', 'Laser basics', ['nextSession' => $this->nextClass(), 'yours' => self::yours(null, false, ['code' => 'sessionScheduled', 'words' => 'A class is coming. Register for it.'])]));

        $page = $this->get('/portal/classes/'.A::id('coming'));

        self::assertPortalPage($page);
        $day = $this->now->addDay()->format('D j F');
        $page->assertSeeTextInOrder(['Next class', $day, 'I\'m interested!', 'A class is scheduled', $day, 'Details']);
        $page->assertSee('href="'.url('/sessions/'.A::id('nextClass')).'" data-mh-page data-testid="programNextClass">'.$day.'</a>', false)
            ->assertSee('href="'.url('/sessions/'.A::id('nextClass')).'" data-mh-page data-testid="programScheduledDetails">Details</a>', false)
            ->assertDontSee('data-testid="programAskForm"', false)
            ->assertDontSeeText('A class is coming. Register for it.');
    }

    public function test_a_program_page_says_what_stops_the_person_in_the_servers_words_and_offers_nothing(): void
    {
        $this->signInAsMember();
        $this->scriptProgram(self::program('members', 'Members basics', ['yours' => self::yours(null, false, ['code' => 'scopeExcludes', 'words' => 'This sign-in cannot ask for classes.'])]));

        $page = $this->get('/portal/classes/'.A::id('members'));

        self::assertPortalPage($page);
        $page->assertSee('data-testid="programMissing">This sign-in cannot ask for classes.</p>', false)
            ->assertDontSee('data-testid="programAskForm"', false)
            ->assertDontSee('data-testid="programAskDisabled"', false)
            ->assertDontSee('data-testid="withdrawSessionRequest"', false);
    }

    public function test_a_nonmember_reads_a_program_for_members_whole_with_the_ask_and_register_drawn_disabled(): void
    {
        $this->signInAsMember();
        $members = ['whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'yours' => self::yours(null, false, ['code' => 'audienceExcludes', 'words' => 'This is for members.'])];
        $this->scriptProgram(self::program('members', 'Members basics', $members));
        $this->api->respond('GET', self::PROGRAMS.'/'.A::id('coming'), 200, self::program('coming', 'Members lathe', ['nextSession' => $this->nextClass(), ...$members]));

        $page = $this->get('/portal/classes/'.A::id('members'));
        $coming = $this->get('/portal/classes/'.A::id('coming'));

        self::assertPortalPage($page);
        $page->assertSeeText('How to use the sample machine safely.')
            ->assertSee('disabled title="This is for members." data-testid="programAskDisabled">I&#039;m interested!', false)
            ->assertDontSee('data-testid="programAskForm"', false);
        $coming->assertSeeText('A class is scheduled')
            ->assertSee('disabled title="This is for members." data-testid="programScheduledRegister">Register', false)
            ->assertDontSee('data-testid="programScheduledDetails"', false);
    }

    public function test_a_program_the_server_does_not_give_the_person_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', self::PROGRAMS.'/'.A::id('gone'), 404, A::refusal('notFound', 'There is no such program.'));

        $this->get('/portal/classes/'.A::id('gone'))->assertNotFound();
    }

    public function test_submit_sends_the_days_and_times_ticked_and_the_page_says_request_sent_once(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', $this->requestsPath(), 201, self::request('mine', ['id' => A::id('quiet'), 'etag' => '"r123f06689dee24644e3333a0efc88909"', 'name' => 'Welding basics'], ['monday', 'saturday'], ['evening']));

        $this->post('/portal/classes/'.A::id('quiet').'/requests', ['idempotencyKey' => str_repeat('k', 32), 'weekdays' => ['saturday', 'monday'], 'timesOfDay' => ['evening']])
            ->assertStatus(303)->assertRedirect(url('/portal/classes/'.A::id('quiet')));

        $call = $this->api->callsTo('POST', $this->requestsPath())[0];
        $this->assertSame(['programId' => A::id('quiet'), 'weekdays' => ['monday', 'saturday'], 'timesOfDay' => ['evening']], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key']);
        $this->scriptProgram(self::program('quiet', 'Welding basics', ['yours' => self::yours(self::request('mine', ['id' => A::id('quiet'), 'etag' => '"r123f06689dee24644e3333a0efc88909"', 'name' => 'Welding basics'], ['monday', 'saturday'], ['evening']), false)]));
        $this->get('/portal/classes/'.A::id('quiet'))->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Interest saved');
        $this->get('/portal/classes/'.A::id('quiet'))->assertOk()->assertDontSeeText('Interest saved');
    }

    public function test_submit_with_nothing_ticked_sends_empty_lists_for_any(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', $this->requestsPath(), 201, self::request('mine', ['id' => A::id('quiet'), 'etag' => '"r123f06689dee24644e3333a0efc88909"', 'name' => 'Welding basics']));

        $this->post('/portal/classes/'.A::id('quiet').'/requests', ['idempotencyKey' => str_repeat('k', 32)])->assertStatus(303);

        $this->assertSame(['programId' => A::id('quiet'), 'weekdays' => [], 'timesOfDay' => []], $this->api->callsTo('POST', $this->requestsPath())[0]['body']);
    }

    public function test_a_refusal_is_shown_on_the_form_in_the_servers_words_with_the_boxes_kept(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', $this->requestsPath(), 409, A::refusal('alreadyRequested', 'You have already asked for this class.'));

        $this->post('/portal/classes/'.A::id('quiet').'/requests', ['idempotencyKey' => str_repeat('k', 32), 'weekdays' => ['friday']])
            ->assertRedirect(url('/portal/classes/'.A::id('quiet')));

        $this->scriptProgram(self::program('quiet', 'Welding basics'));
        $page = $this->get('/portal/classes/'.A::id('quiet'))->assertOk();
        $page->assertSeeTextInOrder(['I\'m interested!', 'You have already asked for this class.', 'Days that suit you']);
        $this->assertMatchesRegularExpression('#value="friday" checked#', (string) $page->getContent());
        $this->assertDoesNotMatchRegularExpression('#value="monday" checked#', (string) $page->getContent());
    }

    public function test_withdraw_on_the_list_comes_back_to_the_list_which_says_so_once(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/sessionRequests/'.A::id('mine'), 200, ['etag' => '"r58e8b3b44b2785f6fbac7c7373d67ea0"', ...self::request('mine', null), 'status' => 'withdrawn', 'endedAt' => A::MOMENT]);

        $this->delete('/portal/classes/requests/'.A::id('mine'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionRequests/'.A::id('mine')));
        $this->scriptList([]);
        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Interest removed');
        $this->get('/portal/classes')->assertOk()->assertDontSeeText('Interest removed');
    }

    public function test_withdraw_on_the_list_acts_in_place_redrawing_both_lists_and_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/sessionRequests/'.A::id('mine'), 200, ['etag' => '"r58e8b3b44b2785f6fbac7c7373d67ea0"', ...self::request('mine', null), 'status' => 'withdrawn', 'endedAt' => A::MOMENT]);

        $this->call('DELETE', '/portal/classes/requests/'.A::id('mine'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed(ShowClasses::LISTS, url('/portal/classes')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/classes'));
        $this->scriptList([self::program('quiet', 'Welding basics')]);
        $html = (string) $this->get('/portal/classes', InPlace::read(ShowClasses::LISTS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowClasses::LISTS);
        $this->assertStringContainsString('data-testid="noSessionRequests"', $parts['sessionRequests']);
        $this->assertStringContainsString('Welding basics', $parts['classPrograms']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Interest removed</div>', $html);
    }

    public function test_withdraw_on_a_program_page_comes_back_to_the_program_page(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/sessionRequests/'.A::id('mine'), 200, ['etag' => '"r7ad9292b87d0f7b874c0c9e600ab9ed0"', ...self::request('mine', ['id' => A::id('asked'), 'etag' => '"ra6bd2547bb49adb5ee3a08e9edff1a2f"', 'name' => 'Lathe basics']), 'status' => 'withdrawn', 'endedAt' => A::MOMENT]);

        $this->delete('/portal/classes/requests/'.A::id('mine'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'programId' => A::id('asked')])->assertRedirect(url('/portal/classes/'.A::id('asked')));

        $this->scriptProgram(self::program('asked', 'Lathe basics'));
        $this->get('/portal/classes/'.A::id('asked'))->assertOk()->assertSeeText('Interest removed');
    }

    public function test_the_form_of_a_suggestion_asks_its_fields(): void
    {
        $this->signInAsMember();
        $this->scriptAreas();

        $page = $this->get('/portal/classes/suggest');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Suggest a class', 'Name', 'Description', 'Area', 'No area', 'Wood shop', 'Metal shop', 'Days that suit you', 'Times that suit you', 'Send']);
        $page->assertSee('action="'.url('/portal/classes/suggestions').'"', false)
            ->assertSee('name="suggestion[name]"', false)->assertSee('name="suggestion[description]"', false)
            ->assertSee('name="suggestion[areaId]"', false)->assertSee('value="'.A::id('wood').'"', false)
            ->assertSee('data-mh-modal-body', false);
    }

    public function test_a_suggestion_sends_the_area_chosen(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', $this->requestsPath(), 201, self::request('suggested', null));

        $this->post('/portal/classes/suggestions', ['idempotencyKey' => str_repeat('s', 32), 'suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => A::id('wood')]])
            ->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $this->assertSame(['suggestion' => ['name' => 'Dovetails', 'description' => 'Hand-cut joints.', 'areaId' => A::id('wood')], 'weekdays' => [], 'timesOfDay' => []], $this->api->callsTo('POST', $this->requestsPath())[0]['body']);
    }

    public function test_a_suggestion_that_names_an_area_offers_message_the_steward_with_its_count_and_one_that_names_none_does_not(): void
    {
        $this->signInAsMember();
        $this->scriptList([], [self::suggestionInArea('inArea', 2), self::request('suggested', null), self::suggestionInArea('noSteward', 0, false)]);

        $page = $this->get('/portal/classes');

        $page->assertSee('href="'.url('/portal/classes/suggestions/'.A::id('inArea').'/messages').'" data-mh-modal data-mh-target="sessionRequests" data-testid="messageSteward">Message the steward (2)</a>', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="messageSteward"'));
        $page->assertDontSee(url('/portal/classes/suggestions/'.A::id('noSteward').'/messages'), false)->assertSeeText('This area has no steward yet.');
    }

    public function test_the_thread_of_a_suggestion_draws_its_messages_newest_first_and_send_writes_one(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->requestsPath(), 200, A::list([self::suggestionInArea('inArea', 2)]));
        $this->api->respond('GET', '/api/v1/sessionRequests/'.A::id('inArea').'/messages', 200, A::list([
            self::suggestionMessage('reply', A::personSummary('steward', 'Sample Steward'), 'steward', 'Yes, on Saturdays.'),
            self::suggestionMessage('asked', A::personSummary('signedIn', 'Sample Member'), 'member', 'Could it use the bench room?'),
        ]));

        $page = $this->get('/portal/classes/suggestions/'.A::id('inArea').'/messages');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Messages about Dovetails', 'With the stewards of Wood shop', 'Sample Steward', 'Yes, on Saturdays.', 'You', 'Could it use the bench room?', 'Your message', 'Send']);

        $this->api->respond('POST', '/api/v1/sessionRequests/'.A::id('inArea').'/messages', 201, self::suggestionMessage('third', A::personSummary('signedIn', 'Sample Member'), 'member', 'Thanks.'));
        $this->post('/portal/classes/suggestions/'.A::id('inArea').'/messages', ['idempotencyKey' => str_repeat('m', 32), 'text' => 'Thanks.'])
            ->assertRedirect(url('/portal/classes/suggestions/'.A::id('inArea').'/messages'));
        $this->assertSame(['text' => 'Thanks.'], $this->api->callsTo('POST', '/api/v1/sessionRequests/'.A::id('inArea').'/messages')[0]['body']);
    }

    public function test_a_suggestion_is_sent_and_the_list_says_suggestion_sent_once(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', $this->requestsPath(), 201, self::request('suggested', null, ['sunday']));

        $this->post('/portal/classes/suggestions', ['idempotencyKey' => str_repeat('s', 32), 'suggestion' => ['name' => ' Sample suggested class ', 'description' => 'Something new.'], 'weekdays' => ['sunday']])
            ->assertStatus(303)->assertRedirect(url('/portal/classes'));

        $this->assertSame(['suggestion' => ['name' => 'Sample suggested class', 'description' => 'Something new.'], 'weekdays' => ['sunday'], 'timesOfDay' => []], $this->api->callsTo('POST', $this->requestsPath())[0]['body']);
        $this->scriptList([], [self::request('suggested', null, ['sunday'])]);
        $this->get('/portal/classes')->assertOk()->assertSeeText('Suggestion sent')->assertSeeText('Sample suggested class');
        $this->get('/portal/classes')->assertOk()->assertDontSeeText('Suggestion sent');
    }

    public function test_a_suggestion_sent_from_the_modal_closes_it_and_redraws_your_requests_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', $this->requestsPath(), 201, self::request('suggested', null, ['sunday']));

        $this->call('POST', '/portal/classes/suggestions', ['idempotencyKey' => str_repeat('s', 32), 'suggestion' => ['name' => 'Sample suggested class', 'description' => 'Something new.']], [], [], InPlace::fromModal(url('/portal/classes')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/classes'));
        $this->scriptList([], [self::request('suggested', null, ['sunday'])]);
        $html = (string) $this->get('/portal/classes', InPlace::read(ShowClasses::LISTS))->assertOk()->getContent();

        $this->assertStringContainsString('Sample suggested class', InPlace::part($html, 'sessionRequests'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Suggestion sent</div>', $html);
    }

    public function test_on_a_program_page_of_its_own_submit_acts_in_place_redrawing_the_side_and_saying_so(): void
    {
        $this->signInAsMember();
        $program = url('/portal/classes/'.A::id('quiet'));
        $this->api->respond('POST', $this->requestsPath(), 201, self::request('mine', ['id' => A::id('quiet'), 'etag' => '"r123f06689dee24644e3333a0efc88909"', 'name' => 'Welding basics'], ['monday'], ['evening']));

        $this->call('POST', '/portal/classes/'.A::id('quiet').'/requests', ['idempotencyKey' => str_repeat('k', 32), 'weekdays' => ['monday'], 'timesOfDay' => ['evening']], [], [], InPlace::pressed(ShowProgram::SIDE, $program))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $program);
        $this->scriptProgram(self::program('quiet', 'Welding basics', ['yours' => self::yours(self::request('mine', ['id' => A::id('quiet'), 'etag' => '"r123f06689dee24644e3333a0efc88909"', 'name' => 'Welding basics'], ['monday'], ['evening']), false)]));
        $html = (string) $this->get('/portal/classes/'.A::id('quiet'), InPlace::read(ShowProgram::SIDE))->assertOk()->getContent();

        $side = InPlace::part($html, ShowProgram::SIDE);
        $this->assertStringContainsString('data-testid="programAsked"', $side);
        $this->assertMatchesRegularExpression('#data-mh-notice data-testid="done">[^<]*Interest saved#', $html, 'What the press did is the page\'s notice.');
    }

    public function test_a_suggestion_refused_goes_back_to_its_form_with_what_was_typed(): void
    {
        $this->signInAsMember();
        $this->scriptAreas();
        $this->api->respond('POST', $this->requestsPath(), 429, A::refusal('overLimit', 'You have five suggestions waiting already.'));

        $this->post('/portal/classes/suggestions', ['idempotencyKey' => str_repeat('s', 32), 'suggestion' => ['name' => 'Sample suggested class', 'description' => 'Something new.']])
            ->assertRedirect(url('/portal/classes/suggest'));

        $page = $this->get('/portal/classes/suggest')->assertOk();
        $page->assertSeeText('You have five suggestions waiting already.')->assertSee('value="Sample suggested class"', false);
    }
}
