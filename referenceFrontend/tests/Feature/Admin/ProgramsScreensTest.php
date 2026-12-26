<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Programs\ProgramSessionsCard;
use App\Http\Controllers\Admin\Programs\ProgramWords;
use App\Http\Controllers\Admin\Programs\ShowProgram;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Pills;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\SessionTermsAnswers;
use Tests\Support\CallsMade;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The admin screens for programs: the list, a new program and a change of one in a modal, the program's page with its
 * lines for the age bands saved together, and retiring, with a default the program does not give never sent as zero, a
 * price sent in minor units of the organization's currency, and each refusal drawn on its own field in the server's
 * words (EVT-1, EVT-5, AGE-4, PRM-13).
 */
final class ProgramsScreensTest extends AdminScreenTestCase
{
    use CallsMade;

    /** The key of a form row's id, which names the level the row keeps: a field of the form, no record. */
    private const string ROW_ID = 'id';

    private const string VIEW = 'events.program.view';

    private const array MANAGE = ['events.program.create', 'events.program.delete', 'events.program.edit', 'events.programInstructor.create', 'events.programInstructor.delete'];

    private const string MARK = 'events.programInstructor.edit';

    /** What the program's page reads for its form beside the program, for a person who may not see the certifications, the places, the tax table or the items. */
    private const array FORM_READS = ['GET /api/v1/rosterTypes', 'GET /api/v1/profileFields', 'GET /api/v1/documents'];

    /** What the program's page reads for its past sessions, with the rest of its reads. */
    private const string PAST_READ = 'GET /api/v1/sessions';

    /** The header the modal's script sends. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

    /** A program's version tag as {@see program()} answers it, which its forms carry. */
    private const string PROGRAM_TAG = '"r69a781824cc8105f0dce0d8d8e1d2e2d"';

    /** The version tag of an instructor's row of the program's list, which its form carries. */
    private const string ROW_TAG = '"r0a0b0c0d0e0f00112233445566778899"';

    /**
     * A program as the API answers it, with three age bands: under 13, 13 to 17, and 18 and over.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function program(string $word, array $fields = []): array
    {
        $program = ['etag' => self::PROGRAM_TAG, ...[
            'id' => A::id($word),
            'name' => 'Safety class one',
            'description' => "How to use the sample machine safely.\nBring closed shoes.\n",
            'pricingLevels' => PricingLevelAnswers::one(['amount' => 0, 'currency' => 'USD'], null, null),
            'lengthSeconds' => 7200,
            'seats' => 6,
            'categories' => [],
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [
                ['fromAge' => 0, 'untilAge' => 13, 'line' => 'notAtAll'],
                ['fromAge' => 13, 'untilAge' => 18, 'line' => 'withGuardian'],
                ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone'],
            ]],
            'rosterType' => 'standard',
            'rosterTypeDeclared' => true, 'itemIds' => [], 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'sessionReviewPictures' => [], 'grantedCertifications' => [],
            'refreshedCertifications' => [],
            'requiredCertifications' => [],

            'needsMoreInstructors' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
        ], ...$fields];
        // What applies is worked out from what it states, the settings as they start where it states none, as the server answers it.
        $program['effectiveTerms'] ??= SessionTermsAnswers::inForce($program);
        if ($program['type'] === 'class') {
            $program['effectiveReviewsAsked'] ??= $program['reviewsAsked'] ?? true;
        }

        return $program;
    }

    /**
     * The program with two prices and a materials fee.
     *
     * @param  string  $word  The word its id is made from.
     * @return array<string, mixed>
     */
    private static function twoPrices(string $word): array
    {
        return self::program($word, [
            'name' => 'Make and take class',
            'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], ['amount' => 3500, 'currency' => 'USD'], ['amount' => 1500, 'currency' => 'USD']),
            'lengthSeconds' => 5400,
            'seats' => 12,
        ]);
    }

    /**
     * Sign in as one who reads and manages programs, the organization's answer giving these terms.
     *
     * @param  array<string, mixed>  $sessionTerms  The organization's terms, as its answer gives them.
     */
    private function signInWithTerms(array $sessionTerms): void
    {
        $permissions = [self::VIEW, ...self::MANAGE];
        $this->signInHolding($permissions);
        $this->api->forgetResponses();
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->signInSessionId, $permissions, self::ACCOUNT_NAME, self::ACCOUNT_ADDRESS));
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"rbf5e9eabc4a92bfb2ba71716f641c627"', ...A::organization(), 'sessionTerms' => $sessionTerms]);
    }

    /**
     * The change form as the program's edit page draws it, with the text of each field kept beside it, and
     * the fields given put in place.
     *
     * @param  array<string, string>  $typed  What was typed otherwise.
     * @param  array<string, string>  $level  What was typed otherwise in its one pricing level's row.
     * @return array<string, mixed>
     */
    private static function edited(array $typed, array $level = []): array
    {
        $row = [self::ROW_ID => PricingLevelAnswers::ID, 'name' => '', 'description' => '', 'memberPrice' => '20.00', 'nonmemberPrice' => '35.00', 'materialsFee' => '15.00', 'limit' => ''];
        $drawn = ['name' => 'Make and take class', 'description' => "How to use the sample machine safely.\nBring closed shoes.\n", 'lengthMinutes' => '90', 'seats' => '12'];

        return [...$drawn, 'pricingLevels' => [[...$row, ...$level]], 'currency' => 'USD', 'drawn' => [...$drawn, 'pricingLevels' => json_encode([$row], JSON_THROW_ON_ERROR)], 'etag' => self::PROGRAM_TAG, ...$typed];
    }

    /**
     * A certification as the API answers it: of no area, never expiring.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, array $fields = []): array
    {
        return $fields + [
            'id' => A::id($word),
            'etag' => '"rdb35383489b214fdd142d4b73de3f302"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * The program's instructors as listProgramInstructors answers them: Avery active, Blake not.
     *
     * @return array<string, mixed>
     */
    private static function instructors(): array
    {
        return A::list([
            ['etag' => '"r3a547113fdb903ba53964144693a9f4c"', 'person' => ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example'], 'active' => true],
            ['etag' => '"re95beb2a9b36369f7acfb63310e1f09a"', 'person' => ['id' => A::id('blake'), 'etag' => '"rcb2d5b350ed29d60b0e111fb6a802c33"', 'name' => 'Blake Example'], 'active' => false],
        ]);
    }

    /**
     * The calls the page made but those the frame of every page makes, each as its method and path.
     *
     * @return list<string>
     */
    private function pageCalls(): array
    {
        return array_values(array_map(
            static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => ! in_array($call['path'], ['/api/v1/tokens/current', '/api/v1/people/'.A::id('signedIn')], true)),
        ));
    }

    /**
     * One line of pills of the page, from its fieldset's opening to its close.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The line's test id.
     */
    private static function line(string $html, string $testid): string
    {
        $at = strpos($html, 'data-testid="'.$testid.'"');
        self::assertIsInt($at, 'The page draws '.$testid.'.');
        $start = (int) strrpos(substr($html, 0, $at), '<fieldset');

        return substr($html, $start, (int) strpos($html, '</fieldset>', $at) - $start);
    }

    /**
     * A program's path at the API.
     *
     * @param  string  $word  The word its id is made from.
     */
    private function programPath(string $word): string
    {
        return '/api/v1/programs/'.A::id($word);
    }

    /**
     * The form's Roster choice, from its opening to the roster scope under it.
     *
     * @param  string  $html  The form's page.
     */
    private static function rosterChoice(string $html): string
    {
        $start = strpos($html, 'data-testid="programRosterType"');
        self::assertIsInt($start, 'The form draws Roster.');

        return substr($html, $start, (int) strpos($html, 'data-testid="programRosterScope"', $start) - $start);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([['id' => A::id('woodwork'), 'etag' => '"r29e41192719c6c5380eaa09518bf1645"', 'name' => 'Woodworking', 'comingSessionCount' => 0], ['id' => A::id('sewing'), 'etag' => '"rdffc9dc176fdf5ebf3ff9ecbefcc112b"', 'name' => 'Sewing', 'comingSessionCount' => 0]]));
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        // The page is the program's form, which offers the doors and tools its classes open: none here.
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        foreach (['members', 'two'] as $word) {
            $this->api->fallback('GET', $this->programPath($word).'/instructors', 200, A::list([]));
        }
    }

    public function test_the_instructors_card_names_each_with_a_link_its_status_and_its_working_actions(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, self::MARK, 'certifications.certificationHolding.create', 'certifications.certificationHolding.revoke', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());

        $page = $this->get('/admin/programs/'.A::id('members'))->assertOk();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Access overrides', 'Sessions', 'Instructors']);
        $page->assertSeeInOrder(['Avery Example', 'data-testid="instructorActive">Teaching</span>', 'data-testid="markNotActive">Pause teaching', 'data-testid="removeInstructor"', 'Blake Example', 'data-testid="instructorNotActive">Paused</span>', 'data-testid="markActive">Resume teaching'], false);
        $page->assertSee('<a href="http://localhost/admin/people/'.A::id('avery').'">Avery Example</a>', false);
        $page->assertSee('data-testid="addInstructor">Add an instructor</a>', false);
        $page->assertSee('action="http://localhost/admin/programs/'.A::id('members').'/instructors/'.A::id('avery').'"', false);
        $page->assertDontSee('disabled title="'.NoPermission::WORDS.'" data-testid="', false);
        $this->assertSame(['GET '.$this->programPath('members'), 'GET '.$this->programPath('members').'/instructors', ...self::FORM_READS, self::PAST_READ], $this->pageCalls());
    }

    public function test_mark_add_and_remove_are_drawn_disabled_for_an_admin_without_each_permission(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());

        $page = $this->get('/admin/programs/'.A::id('members'))->assertOk();

        $page->assertSee('Avery Example')->assertDontSee('admin/people/'.A::id('avery'), false);
        foreach (['markNotActive', 'markActive', 'removeInstructor', 'addInstructor'] as $testid) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="'.$testid.'">/', (string) $page->getContent(), $testid.' is drawn disabled.');
        }
        $page->assertDontSee('/instructors/'.A::id('avery').'"', false)->assertDontSee('admin/programs/'.A::id('members').'/instructors/new', false);
        $this->assertSame(['GET '.$this->programPath('members'), 'GET '.$this->programPath('members').'/instructors', ...self::FORM_READS, self::PAST_READ], $this->pageCalls());
    }

    public function test_an_instructor_without_the_permission_is_offered_mark_active_on_their_own_row_alone(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, A::list([
            ['etag' => '"r3a547113fdb903ba53964144693a9f4c"', 'person' => ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example'], 'active' => true],
            ['etag' => '"re95beb2a9b36369f7acfb63310e1f09a"', 'person' => ['id' => $this->personId, 'etag' => self::SAMPLE_TAG, 'name' => self::ACCOUNT_NAME], 'active' => false],
        ]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn-outline-primary btn-sm" data-testid="markActive">/', $html, 'Their own row.');
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="markNotActive">/', $html, 'Another instructor\'s row.');
    }

    public function test_marking_works_with_only_its_own_permission_and_the_others_stay_disabled(): void
    {
        $this->signInHolding([self::VIEW, self::MARK]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn-outline-primary btn-sm" data-testid="markNotActive">/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="removeInstructor">/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="addInstructor">/', $html);
    }

    public function test_the_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        // Schedule a class goes with the upcoming classes, a card the view permission alone is not shown;
        // Its Sync to button goes with a program's directory syncs shown to be none, which it does not see either.
        $this->assertControlsDisabledNotLeftOut('/admin/programs/'.A::id('members'), [PermissionKey::EventsProgramView], function (): void {
            $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
            $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());
            $this->api->fallback('GET', $this->programPath('members').'/sessions', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/directorySyncs', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/directorySyncTransports', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass()], 'lineTypes' => []]);
            // Discard applies only once a field is changed, which a person who may change nothing cannot do.
        }, ['scheduleClass', 'addProgramDirectorySync', 'discard', 'discardItem']);
    }

    public function test_the_list_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        foreach ([[self::program('members')], []] as $programs) {
            $this->assertControlsDisabledNotLeftOut('/admin/programs', [PermissionKey::EventsProgramView], function () use ($programs): void {
                $this->api->respond('GET', '/api/v1/programs', 200, A::list($programs));
            }, ['findPerson-instructorId']);
        }
    }

    public function test_schedule_a_class_is_drawn_disabled_for_who_may_see_every_event_but_not_manage_them(): void
    {
        $this->signInHolding([self::VIEW, 'events.session.view', 'events.sessionPublisher.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());
        $this->api->fallback('GET', $this->programPath('members').'/sessions', 200, A::list([]));

        self::assertControlDisabled($this->get('/admin/programs/'.A::id('members'))->assertOk(), 'scheduleClass');
    }

    public function test_a_retired_program_draws_no_add_an_instructor(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certificationHolding.create', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'members.person.identify', 'members.personList.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['retiredAt' => A::MOMENT]));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());

        $this->get('/admin/programs/'.A::id('members'))->assertOk()->assertDontSee('data-testid="addInstructor"', false)->assertDontSee('data-testid="needsMoreInstructors"', false)
            ->assertSee('mh-record-head__mark mh-record-head__mark--neutral"', false);
    }

    public function test_the_header_says_needs_more_instructors_only_where_the_program_does(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['needsMoreInstructors' => true]));
        $this->get('/admin/programs/'.A::id('members'))->assertOk()
            ->assertSee('<span class="badge bg-warning-lt" data-testid="needsMoreInstructors">Needs more instructors</span>', false)
            ->assertSee('mh-record-head__mark mh-record-head__mark--warning"', false)
            ->assertSee('data-mh-record-form="programForm"', false);

        $this->api->forgetResponses();
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->get('/admin/programs/'.A::id('members'))->assertOk()->assertDontSee('data-testid="needsMoreInstructors"', false);
    }

    public function test_mark_not_active_and_mark_active_send_the_change_and_come_back_with_their_words(): void
    {
        $this->signInHolding([self::VIEW, self::MARK]);
        $path = $this->programPath('members').'/instructors/'.A::id('avery');
        $url = '/admin/programs/'.A::id('members').'/instructors/'.A::id('avery');
        foreach (['0' => [false, 'Marked not active.'], '1' => [true, 'Marked active.']] as $sent => [$active, $words]) {
            $this->api->respond('PATCH', $path, 200, ['etag' => '"r3a547113fdb903ba53964144693a9f4c"', 'person' => ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example'], 'active' => $active]);

            $this->patch($url, ['etag' => self::ROW_TAG, 'active' => (string) $sent])
                ->assertRedirect('http://localhost/admin/programs/'.A::id('members'))->assertSessionMissing(AdminFeedback::DONE);
        }

        $this->assertSame([['active' => false], ['active' => true]], array_column($this->api->callsTo('PATCH', $path), 'body'));
    }

    public function test_a_refused_mark_is_shown_in_the_servers_words_and_a_bad_active_is_refused_with_no_call(): void
    {
        $this->signInHolding([self::VIEW, self::MARK]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->fallback('GET', $this->programPath('members').'/instructors', 200, self::instructors());
        $path = $this->programPath('members').'/instructors/'.A::id('avery');
        $url = '/admin/programs/'.A::id('members').'/instructors/'.A::id('avery');
        $this->api->respond('PATCH', $path, 404, A::refusal('notFound', 'There is no such instructor of this program.'));

        $sent = $this->from('/admin/programs/'.A::id('members'))->patch($url, ['etag' => self::ROW_TAG, 'active' => '0']);

        $this->assertBackWithRefusal($sent, 'http://localhost/admin/programs/'.A::id('members'), 'There is no such instructor of this program.');
        foreach (['yes', '', 'true'] as $bad) {
            $this->from('/admin/programs/'.A::id('members'))->patch($url, ['etag' => self::ROW_TAG, 'active' => $bad])
                ->assertRedirect('http://localhost/admin/programs/'.A::id('members'))->assertSessionHas(AdminFeedback::REFUSAL);
        }
        $this->from('/admin/programs/'.A::id('members'))->patch($url, ['etag' => self::ROW_TAG])->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
    }

    public function test_a_rows_mark_acts_in_place_redrawing_the_instructors_and_the_head_with_a_refusal_in_the_card(): void
    {
        $this->signInHolding([self::VIEW, self::MARK]);
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->fallback('GET', $this->programPath('members').'/instructors', 200, self::instructors());
        $path = $this->programPath('members').'/instructors/'.A::id('avery');
        $url = '/admin/programs/'.A::id('members').'/instructors/'.A::id('avery');
        $page = 'http://localhost/admin/programs/'.A::id('members');
        $this->api->respond('PATCH', $path, 200, ['etag' => '"r3a547113fdb903ba53964144693a9f4c"', 'person' => ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example'], 'active' => false]);
        $this->api->respond('PATCH', $path, 404, A::refusal('notFound', 'There is no such instructor of this program.'));

        $this->call('PATCH', $url, ['etag' => self::ROW_TAG, 'active' => '0'], [], [], InPlace::pressed(ShowProgram::INSTRUCTORS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowProgram::INSTRUCTORS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowProgram::INSTRUCTORS);
        $this->assertStringContainsString('data-mh-target="'.ShowProgram::INSTRUCTORS.'"', $parts['instructorsList']);
        $this->assertStringNotContainsString('data-testid="done"', $html);

        $this->call('PATCH', $url, ['etag' => self::ROW_TAG, 'active' => '0'], [], [], InPlace::pressed(ShowProgram::INSTRUCTORS, $page.'?instructors=next'))->assertRedirect($page.'?instructors=next');
        $refused = InPlace::part((string) $this->get($page, InPlace::read(ShowProgram::INSTRUCTORS))->getContent(), 'instructorsList');
        $this->assertStringContainsString('data-testid="instructorsRefused"', $refused);
        $this->assertStringContainsString('There is no such instructor of this program.', $refused);
    }

    public function test_delete_and_edits_save_redraw_the_head_and_the_body_in_place(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $page = 'http://localhost/admin/programs/'.A::id('members');
        $this->api->respond('DELETE', $this->programPath('members'), 200, self::program('members', ['retiredAt' => A::MOMENT]));
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members', ['retiredAt' => A::MOMENT]));

        $this->call('DELETE', $page, ['etag' => self::PROGRAM_TAG], [], [], InPlace::pressed(ShowProgram::WHOLE, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowProgram::WHOLE))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowProgram::WHOLE);
        $this->assertStringContainsString('data-testid="retired"', $parts['programHead']);
        $this->assertStringNotContainsString('data-testid="retireProgram"', $parts['programHead']);
        $this->assertStringContainsString('data-testid="save">Save</button>', $parts['programHead']);
        $this->assertStringContainsString('data-mh-target="'.ShowProgram::WHOLE.'" data-testid="programForm"', $parts['programBody'], 'Save redraws the same parts.');
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_program_with_no_instructors_says_so(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $this->get('/admin/programs/'.A::id('members'))->assertOk()->assertSee('No instructors yet');
    }

    public function test_adding_an_instructor_finds_the_person_and_sends_the_addition_and_a_refusal_is_shown_in_the_servers_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certificationHolding.create', 'members.person.identify', 'members.personList.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('avery', 'Avery Example')]));

        $found = $this->get('/admin/programs/'.A::id('members').'/instructors/new?search=avery')->assertOk();
        $found->assertSee('Avery Example')->assertSee('action="http://localhost/admin/programs/'.A::id('members').'/instructors/'.A::id('avery').'"', false);

        $this->api->respond('POST', $this->programPath('members').'/instructors', 201, ['etag' => '"r3a547113fdb903ba53964144693a9f4c"', 'person' => ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example'], 'active' => true]);
        $this->api->respond('POST', $this->programPath('members').'/instructors', 422, A::refusal('renewalMethodNotAllowed', 'This certification is not renewed by a new grant.'));
        $this->put('/admin/programs/'.A::id('members').'/instructors/'.A::id('avery'))->assertRedirect('/admin/programs/'.A::id('members'));
        $this->assertSame([['personId' => A::id('avery')]], array_column($this->api->callsTo('POST', $this->programPath('members').'/instructors'), 'body'));

        $found->assertSee('name="search" value="avery"', false);
        $this->from('/admin/programs/'.A::id('members').'/instructors/new?search=avery')->put('/admin/programs/'.A::id('members').'/instructors/'.A::id('blake'), ['search' => 'avery'])->assertRedirect('/admin/programs/'.A::id('members').'/instructors/new?search=avery');
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('avery', 'Avery Example')]));
        $this->get('/admin/programs/'.A::id('members').'/instructors/new?search=avery')->assertSee('This certification is not renewed by a new grant.')->assertSee('Avery Example');
    }

    public function test_the_guards_refusal_of_adding_an_instructor_is_drawn_beside_the_search_in_the_servers_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certificationHolding.create', 'members.person.identify', 'members.personList.view']);
        $words = 'You can\'t grant Orientation instructor: it carries permissions you don\'t hold by a role. A person who holds them by a role, or a system admin, can grant it.';
        $this->api->respond('POST', $this->programPath('members').'/instructors', 422, A::refusal('permissionNotHeld', $words));
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $this->from('/admin/programs/'.A::id('members').'/instructors/new')->put('/admin/programs/'.A::id('members').'/instructors/'.A::id('avery'))
            ->assertRedirect('/admin/programs/'.A::id('members').'/instructors/new');

        $this->get('/admin/programs/'.A::id('members').'/instructors/new')->assertOk()->assertSee($words);
    }

    public function test_add_an_instructor_opens_its_search_in_a_modal_whose_add_redraws_the_instructors_and_the_head(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, self::MARK, 'certifications.certificationHolding.create', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view']);
        $page = 'http://localhost/admin/programs/'.A::id('members');
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, A::list([]));
        $this->api->respond('POST', $this->programPath('members').'/instructors', 201, ['etag' => '"r3a547113fdb903ba53964144693a9f4c"', 'person' => ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example'], 'active' => true]);
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());

        $opener = $this->get($page)->assertOk();
        $search = $this->get('/admin/programs/'.A::id('members').'/instructors/new', self::FROM_MODAL)->assertOk();
        $this->call('PUT', $page.'/instructors/'.A::id('avery'), [], [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowProgram::INSTRUCTORS))->assertOk()->getContent();

        $opener->assertSee('data-mh-modal data-mh-target="'.ShowProgram::INSTRUCTORS.'" data-testid="addInstructor">Add an instructor</a>', false);
        $search->assertSee('data-mh-modal-body data-mh-modal-stays', false)->assertSee('data-mh-modal-close>Cancel</a>', false);
        $this->assertStringContainsString('Avery Example', InPlace::parts($html, ShowProgram::INSTRUCTORS)['instructorsList']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_removing_an_instructor_sends_the_removal(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certificationHolding.revoke']);
        $this->api->respond('DELETE', $this->programPath('members').'/instructors/'.A::id('avery'), 204);

        $this->delete('/admin/programs/'.A::id('members').'/instructors/'.A::id('avery'))->assertRedirect('/admin/programs/'.A::id('members'));
        $this->assertCount(1, $this->api->callsTo('DELETE', $this->programPath('members').'/instructors/'.A::id('avery')));
    }

    public function test_the_list_shows_each_program_with_its_defaults_and_programs_is_a_group_of_the_menu_of_its_own(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::program('members'), self::twoPrices('two')], 'programsNext'));

        $page = $this->get('/admin/programs');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Programs');
        $page->assertDontSee('<span class="nav-link-title">Add a program</span>', false);
        $entries = array_values(array_filter($this->app->make(AdminMenu::class)->entries(), static fn (AdminMenuEntry $entry): bool => str_starts_with($entry->routeName, 'admin.programs.')));
        $this->assertSame(['admin.programs.index'], array_map(static fn (AdminMenuEntry $entry): string => $entry->routeName, $entries));
        foreach ($entries as $entry) {
            $this->assertSame(AdminMenuGroup::Programs, $entry->shownIn(), 'Programs stand with the sessions.');
        }
        $this->assertTrue($entries[0]->holdsRoute('admin.programs.show'), 'A program\'s page stands under it.');
        $page->assertSee('Safety class one')->assertSee('Make and take class');
        $page->assertSee('<td data-label="A member\'s price">Free</td>', false)->assertSee('<td data-label="A nonmember\'s price">Not set</td>', false);
        $page->assertSee('$20.00')->assertSee('$35.00')->assertSee('$15.00')->assertSee('2 hours')->assertSee('1 hour 30 minutes');
        $page->assertSee('href="http://localhost/admin/programs/'.A::id('members').'?'.e(http_build_query([ListUrl::FIELD => '/admin/programs'])).'" data-testid="programLink"', false);
        $page->assertSee('href="http://localhost/admin/programs/new" data-testid="newProgram">New program</a>', false);
        $page->assertSee('href="http://localhost/admin/programs?cursor=programsNext"', false);
        $page->assertDontSee('minor units')->assertDontSee('notAtAll');
    }

    public function test_the_list_shows_when_each_was_last_offered_its_next_class_and_its_instructors_in_the_warning_tone_at_one_or_none(): void
    {
        $this->signInHolding([self::VIEW, 'events.programInstructor.view', 'events.session.view']);
        $last = CarbonImmutable::now('UTC')->subDays(40)->setTime(12, 0);
        $next = CarbonImmutable::now('UTC')->addDays(9)->setTime(12, 0);
        $class = static fn (string $word, CarbonImmutable $at): array => ['id' => A::id($word), 'etag' => '"r0000000000000000000000000000c1a5"', 'title' => 'Make and take class', 'startsAt' => $at->format('Y-m-d\TH:i:s\Z')];
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([
            self::program('members', ['instructorCount' => 0]),
            ['etag' => '"r71f5fae0e14f14ec0b69fbd0a635ee2e"', ...self::twoPrices('one'), 'instructorCount' => 1, 'lastSession' => $class('last', $last), 'nextSession' => $class('next', $next)],
            ['etag' => '"r3db048a626795ff6b24aecf2e593449a"', ...self::twoPrices('two'), 'name' => 'Laser cutting', 'instructorCount' => 2],
        ]));

        $page = self::squeezed((string) $this->get('/admin/programs')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#'.implode('.*', array_map(static fn (string $part): string => preg_quote($part, '#'), ['<th scope="col">Name</th>', '<th scope="col">Type</th>', '<th scope="col">Last offered</th>', '<th scope="col">Next session</th>', '<th scope="col">Instructors</th>', '<th scope="col">A member&#039;s price</th>'])).'#s', $page);
        $this->assertStringContainsString('<td data-testid="lastOffered" data-label="Last offered"><span class="text-secondary">Never</span></td>', $page);
        $this->assertStringContainsString('<td data-testid="nextClass" data-label="Next session"><span class="text-secondary">None scheduled</span></td>', $page);
        $this->assertStringContainsString('<a href="http://localhost/admin/sessions/'.A::id('last').'">'.$last->format('j M Y').'</a>', $page);
        $this->assertStringContainsString('<a href="http://localhost/admin/sessions/'.A::id('next').'">'.$next->format('j M Y').'</a>', $page);
        $this->assertStringContainsString('<td data-testid="instructorCount" data-label="Instructors"><span class="badge bg-warning-lt" title="One instructor or none">0</span></td>', $page);
        $this->assertStringContainsString('<td data-testid="instructorCount" data-label="Instructors"><span class="badge bg-warning-lt" title="One instructor or none">1</span></td>', $page);
        $this->assertStringContainsString('<td data-testid="instructorCount" data-label="Instructors">2</td>', $page);
    }

    public function test_the_list_draws_no_instructors_column_where_the_api_gives_no_count_and_no_link_to_a_class_the_person_may_not_open(): void
    {
        $this->signInHolding([self::VIEW]);
        $last = CarbonImmutable::now('UTC')->subDays(40)->setTime(12, 0);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([
            ['etag' => '"red0d4bb842c9e194e3cb73ce03e253ed"', ...self::program('members'), 'lastSession' => ['id' => A::id('last'), 'etag' => '"r0000000000000000000000000000c1a5"', 'title' => 'Safety class one', 'startsAt' => $last->format('Y-m-d\TH:i:s\Z')]],
        ]));

        $page = self::squeezed((string) $this->get('/admin/programs')->assertOk()->getContent());

        $this->assertStringNotContainsString('Instructors</th>', $page);
        $this->assertStringNotContainsString('data-testid="instructorCount"', $page);
        $this->assertStringContainsString('<td data-testid="lastOffered" data-label="Last offered">'.$last->format('j M Y').'</td>', $page);
    }

    public function test_a_person_who_may_only_see_programs_is_offered_no_way_to_change_one(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::program('members')]));
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $list = $this->get('/admin/programs');
        $program = $this->get('/admin/programs/'.A::id('members'));

        self::assertAdminPage($list);
        $list->assertSee('Safety class one')->assertDontSee('admin/programs/create', false);
        self::assertControlDisabled($list, 'newProgram');
        self::assertAdminPage($program);
        self::assertControlDisabled($program, 'retireProgram');
        $inMore = HTMLDocument::createFromString((string) $program->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="more"] [data-testid="retireProgram"]');
        $this->assertSame('BUTTON', $inMore?->tagName, 'Delete is drawn disabled in More, never left out.');
        $this->assertSame('Delete, '.NoPermission::WORDS, $inMore->textContent, 'The kit\'s sentence stands under its words, a title alone never showing on a line of the list.');
        self::assertControlDisabled($program, 'save');
        $program->assertDontSee('data-testid="discard"', false)->assertDontSee('data-testid="discardItem"', false);
        $program->assertDontSee('data-testid="ageLinesForm"', false)->assertDontSee('/edit"', false);
        $html = (string) $program->getContent();
        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="programOwnFields"#', $html, 'Every field of the program is drawn disabled.');
        $this->assertStringContainsString('name="whoCanCome[ageLines][1][line]" value="withGuardian" checked', $html);
        $this->assertStringContainsString('name="whoCanCome[ageLines][0][line]" value="notAtAll" checked', $html);
    }

    public function test_an_empty_list_says_what_to_do_and_the_menu_lacks_programs_for_who_may_not_see_them(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $page = $this->get('/admin/programs');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noPrograms"', false)->assertSee('No program yet. Create one, and its sessions can then be created from it.');

        $this->api->forgetResponses();
        $this->app->forgetScopedInstances();
        $this->signInHolding(['system.setting.view']);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));
        $other = $this->get('/admin')->assertOk();
        self::assertMenuDisables($other, 'Programs');
    }

    public function test_a_new_programs_page_is_the_program_page_empty_with_back_alone_and_create_and_its_form_sent_as_a_page(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);

        $page = $this->get('/admin/programs/new');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'It is no modal.');
        $head = self::between($html, 'data-testid="recordHead"', 'id="programBody"');
        $this->assertStringContainsString('<h1 class="page-title">New program</h1>', $head);
        $this->assertStringContainsString('aria-label="Back to Programs" data-testid="stepping"', $head, 'Back says where it leads.');
        $this->assertStringContainsString('href="http://localhost/admin/programs" title="Back to Programs" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="previous"', $head);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary btn-sm" form="programForm" id="programHeadSave" data-mh-record-save(="")? data-testid="save">Create</button>#', $head, 'Create stands where Save stands, to press.');
        $this->assertStringNotContainsString('data-testid="more"', $head, 'No More.');
        $this->assertStringNotContainsString('data-testid="discard"', $head, 'No Discard: Back is the way out.');
        $this->assertSame(['programDetails', 'programPrices', 'programRoster', 'programDocumentsAndItems'], self::sectionLinks($head), 'The program\'s first four sections, the fourth with its documents.');
        $this->assertStringContainsString('action="http://localhost/admin/programs" enctype="multipart/form-data"', $html);
        $this->assertMatchesRegularExpression('#data-mh-file-not-arrived="[^"]+"\s+data-mh-page\s+data-testid="programForm"#', $html, 'Its answer is another address, so it is sent as a page.');
        $this->assertStringNotContainsString('name="_method"', $html);
        $this->assertStringNotContainsString('name="etag"', $html);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[^"]{16,}"/', $html);
        $this->assertStringContainsString('<input type="hidden" name="currency" value="USD">', $html);
        $this->assertStringContainsString('<legend class="form-label">Pricing levels and seats, in USD</legend>', $html);
        foreach (['programDates', 'refreshes', 'instructorPay', 'sectionClasses'] as $only) {
            $this->assertStringNotContainsString('data-testid="'.$only.'"', $html, 'Only a program that exists has '.$only.'.');
        }
        $this->assertStringNotContainsString('<form', self::between($html, 'data-testid="programForm"', '</form>'), 'No form inside its form.');
    }

    public function test_the_programs_description_is_written_in_the_documents_editor_with_no_files(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);

        $html = (string) $this->get('/admin/programs/new')->getContent();

        $this->assertMatchesRegularExpression('#<textarea class="form-control" id="program-description" name="description" rows="8" data-mh-document-editor="data-mh-document-editor" data-mh-document-files="\[\]"#', $html, 'The description is the editor\'s text area, with no files to insert.');
        $this->assertStringContainsString('<script src="/assets/documentEditor.js?v=', $html, 'The page loads the editor.');
        $this->assertStringNotContainsString('as plain text', $html);
    }

    public function test_a_new_programs_page_draws_its_fields_and_create_disabled_for_a_person_who_may_not_make_one(): void
    {
        $this->signInHolding([self::VIEW]);

        $page = $this->get('/admin/programs/new');

        self::assertAdminPage($page);
        self::assertControlDisabled($page, 'save');
        $this->assertStringStartsWith('Create', trim((string) HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="save"]')?->textContent));
        $this->assertMatchesRegularExpression('#<fieldset disabled data-testid="programOwnFields"#', (string) $page->getContent(), 'Its fields are drawn disabled, never left out.');
        $page->assertSee('name="name"', false)->assertSee('data-testid="programNoPermission"', false);
    }

    public function test_a_new_program_sends_its_prices_in_minor_units_and_leaves_out_every_default_left_empty(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));

        $sent = $this->from('/admin/programs/new')->post('/admin/programs', [
            'type' => 'class', 'name' => 'Safety class one', 'description' => '', 'currency' => 'USD',
            'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '', 'materialsFee' => '12.5']],
            'lengthMinutes' => '120', 'seats' => '', 'idempotencyKey' => str_repeat('k', 20),
        ]);

        $sent->assertRedirect('http://localhost/admin/programs/'.A::id('made'))->assertSessionMissing(AdminFeedback::DONE);
        $call = $this->api->callsTo('POST', '/api/v1/programs')[0];
        $this->assertSame([
            'name' => 'Safety class one',
            'type' => 'class',
            'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => 'USD'], 'materialsFee' => ['amount' => 1250, 'currency' => 'USD']]],
            'lengthSeconds' => 7200,
        ], $call['body'], 'An empty price, an empty description and empty seats are left out; zero is sent as zero.');
        $this->assertSame(str_repeat('k', 20), $call['headers']['Idempotency-Key']);
    }

    public function test_a_new_programs_page_draws_a_line_for_each_of_the_organizations_age_bands_and_create_sends_them(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));

        $html = (string) $this->get('/admin/programs/new')->getContent();
        $sent = $this->from('/admin/programs/new')->post('/admin/programs', [
            'type' => 'class', 'name' => 'Safety class one', 'description' => '', 'currency' => 'USD',
            'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '', 'materialsFee' => '']],
            'lengthMinutes' => '120', 'seats' => '', 'idempotencyKey' => str_repeat('k', 20),
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [
                ['fromAge' => '0', 'line' => 'notAtAll'], ['fromAge' => '16', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone'],
            ]],
        ]);

        foreach ([0 => '0', 1 => '16', 2 => '18'] as $place => $fromAge) {
            $this->assertStringContainsString('<input type="hidden" name="whoCanCome[ageLines]['.$place.'][fromAge]" value="'.$fromAge.'">', $html);
            $this->assertStringContainsString('name="whoCanCome[ageLines]['.$place.'][line]" value="alone" checked', $html, 'Each band starts on its own.');
        }
        $this->assertStringNotContainsString('until it is created', $html);
        $sent->assertRedirect('http://localhost/admin/programs/'.A::id('made'));
        $this->assertSame(['audience' => 'everyone', 'ageLines' => [
            ['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone'],
        ]], ((array) $this->api->callsTo('POST', '/api/v1/programs')[0]['body'])['whoCanCome'] ?? null);
    }

    public function test_the_program_forms_tick_refund_materials_fee_follows_the_switch_and_sends_its_own_only_while_it_is_off(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, PermissionKey::SystemSettingView->value]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['cancelSecondsBefore' => 172800, 'keepsMaterialsFee' => true]));
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        foreach (range(1, 3) as $press) {
            $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        }
        $tickOf = static fn (string $html): ?Element => HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="termsCancelRow"] input[type="checkbox"][name="keepsMaterialsFee"]');

        $new = $tickOf((string) $this->get('/admin/programs/new', self::FROM_MODAL)->getContent());
        $own = $tickOf((string) $this->get('/admin/programs/'.A::id('members'))->getContent());
        $typed = ['type' => 'class', 'name' => 'Safety class one', 'description' => '', 'currency' => 'USD', 'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '', 'materialsFee' => '12.5']], 'lengthMinutes' => '', 'seats' => ''];
        $deadlines = ['registrationClosesHoursBefore' => ['amount' => '0', 'unit' => 'hours'], 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '50'];
        $this->post('/admin/programs', [...$typed, 'followsOrganizationSettings' => '1', 'idempotencyKey' => str_repeat('k', 20)])->assertRedirect('http://localhost/admin/programs/'.A::id('made'));
        $this->post('/admin/programs', [...$typed, ...$deadlines, 'followsOrganizationSettings' => '0', 'keepsMaterialsFee' => '1', 'idempotencyKey' => str_repeat('m', 20)])->assertRedirect('http://localhost/admin/programs/'.A::id('made'));
        $edited = self::edited([]);
        $drawnOwn = [...$edited['drawn'], 'registrationClosesHoursBefore' => '0', 'cancelHoursBefore' => '72', 'cancellationFeePercent' => '50'];
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, ...$deadlines, 'drawn' => [...$drawnOwn, 'keepsMaterialsFee' => '1'], 'followsOrganizationSettings' => '0', 'keepsMaterialsFee' => '0']);
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, ...$deadlines, 'drawn' => [...$drawnOwn, 'keepsMaterialsFee' => ''], 'followsOrganizationSettings' => '0', 'keepsMaterialsFee' => '1']);
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, 'drawn' => [...$edited['drawn'], 'keepsMaterialsFee' => '1'], 'followsOrganizationSettings' => '1']);

        $this->assertNotNull($new, 'The tick stands in the row Cancel for a full refund.');
        $this->assertSame(['Refund materials fee', '0', true, true], [trim((string) $new->parentElement?->textContent), $new->getAttribute('value'), $new->hasAttribute('checked'), $new->closest('fieldset')?->hasAttribute('disabled')], 'A new program follows the setting, which refunds the fee, the tick disabled.');
        $this->assertSame([false, false], [$own?->hasAttribute('checked'), $own?->closest('fieldset')?->hasAttribute('disabled')], 'A program that keeps the fee draws it unticked, its own.');
        $bodies = array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body');
        $this->assertSame(['keepsMaterialsFee' => null], array_intersect_key((array) $bodies[0], ['keepsMaterialsFee' => true]), 'On, a new program is sent null.');
        $this->assertTrue(((array) $bodies[1])['keepsMaterialsFee'] ?? null, 'Off and unticked, the fee is kept.');
        $this->assertSame([['keepsMaterialsFee' => false], ['keepsMaterialsFee' => true], ['keepsMaterialsFee' => null]], array_map(static fn (mixed $body): array => array_intersect_key((array) $body, ['keepsMaterialsFee' => true]), array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body')), 'Off, the tick as it differs from what was drawn; on, null where the program stated its own.');
    }

    public function test_the_program_form_draws_its_class_terms_in_hours_or_days_and_the_fee_and_sends_those_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['cancelSecondsBefore' => 172800, 'registrationClosesSecondsBefore' => 18000, 'cancellationFeePercent' => 75]));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $drawn = [...self::edited([])['drawn'], 'registrationClosesHoursBefore' => '5', 'cancelHoursBefore' => '48', 'cancellationFeePercent' => '75'];

        $page = $this->get('/admin/programs/'.A::id('members'));
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited([]), 'drawn' => $drawn,
            'registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours'], 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '30']);

        $page->assertSeeInOrder(['Registration and cancellation', 'Registration closes', 'Cancel for a full refund', 'Cancellation fee after deadline'], false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="2"#', $html);
        $this->assertMatchesRegularExpression('#name="registrationClosesHoursBefore\[amount\]"\s+value="5"#', $html);
        $this->assertMatchesRegularExpression('#name="cancellationFeePercent"\s+value="75"#', $html, 'The record\'s fee is drawn as it is.');
        $this->assertSame([['cancelSecondsBefore' => 259200, 'cancellationFeePercent' => 30]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'), 'The fee is sent as typed.');
    }

    public function test_the_cancellation_fee_row_is_drawn_hidden_while_the_full_refund_deadline_is_at_the_start_and_shown_otherwise(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['cancelSecondsBefore' => 0]));
        $this->api->respond('GET', $this->programPath('two'), 200, self::program('two', ['cancelSecondsBefore' => 86400]));

        $row = static fn (string $html): ?Element => HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="termsFeeRow"]');
        $atStart = $row((string) $this->get('/admin/programs/'.A::id('members'))->getContent());
        $before = $row((string) $this->get('/admin/programs/'.A::id('two'))->getContent());
        $empty = $row((string) $this->get('/admin/programs/new', self::FROM_MODAL)->getContent());

        $this->assertNotNull($atStart);
        $this->assertSame([true, 'cancelHoursBefore[amount]'], [$atStart->hasAttribute('hidden'), $atStart->getAttribute('data-mh-shown-when-not-zero')], 'At the start nothing comes after the deadline, and the script keeps the row with the field.');
        $this->assertFalse($before?->hasAttribute('hidden'));
        $this->assertFalse($empty?->hasAttribute('hidden'), 'An empty deadline follows the setting, so the row stands.');
    }

    public function test_a_new_program_follows_the_organizations_settings_with_its_rows_disabled_showing_their_values(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, PermissionKey::SystemSettingView->value]);

        $html = (string) $this->get('/admin/programs/new')->getContent();

        $table = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="termsFields"]');
        $this->assertNotNull($table);
        $this->assertSame('Registration and cancellation', trim((string) $table->querySelector('legend')?->textContent));
        $this->assertSame(['Before the session starts', 'Until'], array_map(static fn (Element $heading): string => trim((string) $heading->textContent), iterator_to_array($table->querySelectorAll('thead th'))));
        $switch = $table->querySelector('input[type="checkbox"][name="followsOrganizationSettings"]');
        $this->assertNotNull($switch, 'The switch heads the table.');
        $this->assertSame(['1', true], [$switch->getAttribute('value'), $switch->hasAttribute('checked')], 'A new program starts following the settings.');
        $rows = [];
        foreach ($table->querySelectorAll('tbody tr') as $row) {
            $amount = $row->querySelector('input[type="number"]');
            $rows[] = [trim((string) $row->querySelector('th')?->textContent), $amount?->getAttribute('value'), $row->querySelector('option[selected]')?->getAttribute('value'), $row->querySelector('fieldset[disabled]') !== null];
        }
        $this->assertSame([
            ['Registration closes', '0', 'hours', true],
            ['Switch pricing level', '', 'hours', true],
            ['Cancel for a full refund', '1', 'days', true],
            ['Cancellation fee after deadline', '100', null, true],
        ], $rows, 'The rows are disabled, each showing the setting in its own unit, Switch pricing level empty where the setting allows none.');
        $this->assertStringContainsString('Not allowed', (string) $table->querySelector('[data-testid="termsOptionChangeRow"]')?->textContent);
        $this->assertSame(5, $table->querySelectorAll('fieldset[data-mh-enabled-when="followsOrganizationSettings:"]')->length, 'The script enables the four rows and the tick while the switch is off.');
        $this->assertStringContainsString('Each new class of it starts with these as its own. Set on the Session settings page; switch it off to set this program&#039;s own.', $html);
        $this->assertNotNull($table->querySelector('[data-testid="termsCancelRow"] input[type="checkbox"][name="keepsMaterialsFee"]'), 'The tick stands in the row Cancel for a full refund.');
        $this->assertNull($table->querySelector('[data-testid="termsOptionChangeRow"] input[type="checkbox"]'), 'The row Switch pricing level carries no tick.');
        $this->assertStringNotContainsString('placeholder="0"', $html);
    }

    public function test_a_program_with_terms_of_its_own_draws_the_switch_off_and_its_rows_enabled(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, PermissionKey::SystemSettingView->value]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['cancelSecondsBefore' => 172800]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();

        $table = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="termsFields"]');
        $this->assertNotNull($table);
        $this->assertFalse($table->querySelector('input[name="followsOrganizationSettings"][type="checkbox"]')?->hasAttribute('checked'));
        $this->assertNull($table->querySelector('fieldset[disabled]'), 'Its rows can be typed in.');
        $this->assertSame(['0', '2', '100'], array_map(static fn (string $name): string => (string) $table->querySelector('input[name="'.$name.'"]')?->getAttribute('value'), ['registrationClosesHoursBefore[amount]', 'cancelHoursBefore[amount]', 'cancellationFeePercent']), 'Its own value, and the setting\'s where it holds none.');
    }

    public function test_a_program_with_terms_of_its_own_sends_only_the_term_set_and_leaves_the_others_to_the_settings(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['cancelSecondsBefore' => 172800]));
        $this->api->respond('PATCH', $this->programPath('members'), 200, self::program('members'));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();
        $terms = [];
        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('input[name^="drawn["]') as $input) {
            $terms[substr((string) $input->getAttribute('name'), 6, -1)] = (string) $input->getAttribute('value');
        }
        $terms = array_intersect_key($terms, array_flip(['registrationClosesHoursBefore', 'pricingLevelChangeHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent', 'keepsMaterialsFee', 'followsOrganizationSettings']));
        $this->assertEqualsCanonicalizing(['registrationClosesHoursBefore' => '0', 'pricingLevelChangeHoursBefore' => 'none', 'cancelHoursBefore' => '48', 'cancellationFeePercent' => '100', 'keepsMaterialsFee' => '0', 'followsOrganizationSettings' => '0'], $terms, 'A term the program leaves to the settings is drawn as the value in force.');
        $edited = self::edited(['followsOrganizationSettings' => '0']);
        $this->patch('/admin/programs/'.A::id('members'), [...$edited, 'registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours'], 'pricingLevelChangeHoursBefore' => ['amount' => '', 'unit' => 'hours'],
            'cancelHoursBefore' => ['amount' => '2', 'unit' => 'days'], 'cancellationFeePercent' => '100', 'keepsMaterialsFee' => '0', 'drawn' => [...$edited['drawn'], ...$terms]]);

        $this->assertSame([['registrationClosesSecondsBefore' => 18000]], array_column($this->api->callsTo('PATCH', $this->programPath('members')), 'body'), 'Only the term typed otherwise is sent.');
    }

    public function test_the_switch_off_sends_the_three_typed_and_refuses_one_left_empty_and_on_sends_each_as_null(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        $typed = ['type' => 'class', 'name' => 'Safety class one', 'description' => '', 'currency' => 'USD', 'pricingLevels' => [['memberPrice' => '0']], 'lengthMinutes' => '', 'seats' => ''];
        $deadlines = ['registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours'], 'cancelHoursBefore' => ['amount' => '2', 'unit' => 'days'], 'cancellationFeePercent' => '50'];

        $this->post('/admin/programs', [...$typed, ...$deadlines, 'followsOrganizationSettings' => '0', 'idempotencyKey' => str_repeat('k', 20)])->assertRedirect('http://localhost/admin/programs/'.A::id('made'));
        $this->post('/admin/programs', [...$typed, ...$deadlines, 'followsOrganizationSettings' => '1', 'idempotencyKey' => str_repeat('m', 20)])->assertRedirect('http://localhost/admin/programs/'.A::id('made'));
        $empty = $this->from('/admin/programs/new')->post('/admin/programs', [...$typed, ...$deadlines, 'cancellationFeePercent' => '', 'followsOrganizationSettings' => '0', 'idempotencyKey' => str_repeat('n', 20)]);

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body');
        $this->assertCount(2, $bodies, 'A row left empty with the switch off sends nothing.');
        $this->assertSame([18000, 172800, 50], [$bodies[0]['registrationClosesSecondsBefore'] ?? null, $bodies[0]['cancelSecondsBefore'] ?? null, $bodies[0]['cancellationFeePercent'] ?? null]);
        $this->assertEqualsCanonicalizing(['registrationClosesSecondsBefore' => null, 'cancelSecondsBefore' => null, 'cancellationFeePercent' => null], array_intersect_key((array) $bodies[1], array_flip(['registrationClosesSecondsBefore', 'cancelSecondsBefore', 'cancellationFeePercent'])), 'On, each is sent as null, so the program follows the settings.');
        $empty->assertRedirect('http://localhost/admin/programs/new');
        $again = $this->get('/admin/programs/new');
        $again->assertSee('Enter a number, or use the organization&#039;s settings.', false);
        $this->assertFalse(HTMLDocument::createFromString((string) $again->getContent(), LIBXML_NOERROR)->querySelector('input[name="followsOrganizationSettings"][type="checkbox"]')?->hasAttribute('checked'), 'The switch is drawn as it was sent.');
    }

    public function test_registration_stands_under_prices_and_seats_above_the_levels_and_a_change_of_it_is_sent(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));

        $html = (string) $this->get('/admin/programs/'.A::id('two'))->assertOk()->getContent();
        $edited = self::edited(['registration' => 'none']);
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, 'drawn' => [...$edited['drawn'], 'registration' => 'here']]);
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, 'registration' => 'here', 'drawn' => [...$edited['drawn'], 'registration' => 'here']]);

        $prices = substr($html, (int) strpos($html, 'id="programPrices"'), (int) strpos($html, 'id="programRoster"') - (int) strpos($html, 'id="programPrices"'));
        $this->assertMatchesRegularExpression('#<legend class="form-label">Registration</legend>.*name="registration" value="here" checked.*Required: people register here.*name="registration" value="none".*Not needed: just show up.*It is free\..*data-testid="pricingLevels#s', $prices, 'The two choices, above the pricing levels.');
        $this->assertStringContainsString('name="drawn[registration]" value="here"', $html);
        $this->assertSame([['registration' => 'none']], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'), 'Sent where it changed, and not where it stands as drawn.');
    }

    public function test_registration_is_drawn_disabled_for_a_person_who_may_not_manage_programs(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));

        $html = (string) $this->get('/admin/programs/'.A::id('two'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<fieldset[^>]*disabled[^>]*data-testid="registrationChoices"|data-testid="registrationChoices"[^>]*disabled#', $html, 'Drawn disabled, never left out.');
        $this->assertStringContainsString(NoPermission::WORDS, substr($html, (int) strpos($html, 'data-testid="registrationChoices"'), 3000));
    }

    public function test_switching_a_program_with_terms_of_its_own_to_the_settings_sends_each_as_null(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $edited = self::edited(['followsOrganizationSettings' => '1']);

        $this->patch('/admin/programs/'.A::id('two'), [...$edited, 'drawn' => [...$edited['drawn'], 'registrationClosesHoursBefore' => '', 'cancelHoursBefore' => '48', 'cancellationFeePercent' => '75']]);

        $this->assertSame([['cancelSecondsBefore' => null, 'cancellationFeePercent' => null]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'), 'Only what the program held is cleared.');
    }

    public function test_switch_pricing_level_emptied_with_the_switch_off_allows_none_and_switched_on_follows_the_setting(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $own = ['registrationClosesHoursBefore' => ['amount' => '0', 'unit' => 'hours'], 'cancelHoursBefore' => ['amount' => '2', 'unit' => 'days'], 'cancellationFeePercent' => '75'];
        $drawn = ['registrationClosesHoursBefore' => '0', 'cancelHoursBefore' => '48', 'cancellationFeePercent' => '75'];
        $off = [...self::edited(['followsOrganizationSettings' => '0']), ...$own, 'pricingLevelChangeHoursBefore' => ['amount' => '', 'unit' => 'hours']];
        $on = self::edited(['followsOrganizationSettings' => '1']);

        $this->patch('/admin/programs/'.A::id('two'), [...$off, 'drawn' => [...$off['drawn'], ...$drawn, 'pricingLevelChangeHoursBefore' => '24']]);
        $this->patch('/admin/programs/'.A::id('two'), [...$on, 'drawn' => [...$on['drawn'], 'registrationClosesHoursBefore' => '', 'cancelHoursBefore' => '', 'cancellationFeePercent' => '', 'pricingLevelChangeHoursBefore' => 'none']]);

        $this->assertSame([['pricingLevelChangeAllowed' => false], ['pricingLevelChangeSecondsBefore' => null, 'pricingLevelChangeAllowed' => true]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'));
    }

    public function test_a_new_programs_rows_and_reviews_show_the_organizations_terms_in_force_and_no_setting_is_read(): void
    {
        $this->signInWithTerms(['registrationClosesSecondsBefore' => 18000, 'pricingLevelChangeAllowed' => true, 'cancelSecondsBefore' => 259200, 'cancellationFeePercent' => 30, 'keepsMaterialsFee' => true, 'reviewsAsked' => false, 'pricingLevelChangeSecondsBefore' => 43200]);

        $html = (string) $this->get('/admin/programs/new')->getContent();

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $table = $document->querySelector('[data-testid="termsFields"]');
        $this->assertNotNull($table);
        $this->assertSame(['5', '12', '3', '30'], array_map(static fn (string $name): string => (string) $table->querySelector('input[name="'.$name.'"]')?->getAttribute('value'), ['registrationClosesHoursBefore[amount]', 'pricingLevelChangeHoursBefore[amount]', 'cancelHoursBefore[amount]', 'cancellationFeePercent']), 'Each row shows the organization\'s value in force, as its answer gives it.');
        $this->assertSame(5, $table->querySelectorAll('fieldset[disabled]')->length);
        $this->assertFalse($table->querySelector('input[type="checkbox"][name="keepsMaterialsFee"]')?->hasAttribute('checked'), 'The fee is kept, so Refund materials fee stands unticked.');
        $this->assertFalse($document->querySelector('[data-testid="programReviews"] input[type="checkbox"][name="reviewsAsked"]')?->hasAttribute('checked'), 'Reviews show the organization\'s, off.');
        $this->assertSame([], array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => str_starts_with((string) $call['path'], '/api/v1/settings/')), 'No setting is read to draw the form.');
    }

    public function test_a_program_that_follows_the_settings_shows_the_terms_in_force_its_answer_gives_and_no_setting_is_read(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['effectiveTerms' => SessionTermsAnswers::inForce(['cancelSecondsBefore' => 259200, 'keepsMaterialsFee' => true]), 'effectiveReviewsAsked' => false]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $table = $document->querySelector('[data-testid="termsFields"]');
        $this->assertNotNull($table);
        $this->assertTrue($table->querySelector('input[type="checkbox"][name="followsOrganizationSettings"]')?->hasAttribute('checked'));
        $this->assertSame('3', $table->querySelector('input[name="cancelHoursBefore[amount]"]')?->getAttribute('value'), 'The row shows the value in force, three days.');
        $this->assertFalse($table->querySelector('input[type="checkbox"][name="keepsMaterialsFee"]')?->hasAttribute('checked'));
        $this->assertFalse($document->querySelector('[data-testid="programReviews"] input[type="checkbox"][name="reviewsAsked"]')?->hasAttribute('checked'));
        $this->assertSame([], array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => str_starts_with((string) $call['path'], '/api/v1/settings/')), 'No setting is read to draw the program.');
    }

    public function test_the_programs_page_reads_its_completers_syncs_with_the_program_as_its_include(): void
    {
        $this->signInHolding([self::VIEW, 'messages.directorySync.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->fallback('GET', $this->programPath('members').'/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/directorySyncs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/directorySyncTransports', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass()], 'lineTypes' => []]);

        $this->get('/admin/programs/'.A::id('members'))->assertOk();

        $this->assertSame('sessions,directorySyncs', $this->api->callsTo('GET', $this->programPath('members'))[0]['query']['include'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/directorySyncs'), 'The completers\' syncs come with the program, and no list of them is read alone.');
        $this->assertSame(['/api/v1/tokens/current', $this->programPath('members'), $this->programPath('members').'/instructors', '/api/v1/rosterTypes', '/api/v1/profileFields', '/api/v1/documents', '/api/v1/sessions', '/api/v1/directorySyncTransports'], array_column($this->api->callsBesideTheOrganization(), 'path'), 'Beside the frame, the program with its parts, and what its cards and its form draw.');
    }

    public function test_the_deadlines_table_is_drawn_disabled_whole_with_the_kits_words_for_a_person_who_may_not_change_the_program(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->fallback('GET', $this->programPath('members').'/sessions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/directorySyncs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/directorySyncTransports', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass()], 'lineTypes' => []]);

        $page = $this->get('/admin/programs/'.A::id('members'));

        $page->assertOk();
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<fieldset[^>]*\bdisabled\b[^>]*data-testid="termsFields"|<fieldset[^>]*data-testid="termsFields"[^>]*\bdisabled\b#', $html, 'The whole table is disabled, never left out.');
        $this->assertStringContainsString('data-testid="termsFields-noPermission">'.NoPermission::WORDS.'</p>', $html);
    }

    public function test_an_amount_that_cannot_be_read_is_marked_on_its_field_and_nothing_is_sent(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);

        $sent = $this->from('/admin/programs/new')->post('/admin/programs', ['type' => 'class', 'name' => 'Safety class one', 'currency' => 'USD', 'pricingLevels' => [['memberPrice' => '12.345']], 'seats' => 'six', 'idempotencyKey' => str_repeat('k', 20)]);

        $sent->assertRedirect('http://localhost/admin/programs/new');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs'));
        $page = $this->get('/admin/programs/new');
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="program-pricingLevels-0-memberPrice" name="pricingLevels\[0\]\[memberPrice\]"\s+value="12.345"/', $html);
        $page->assertSee('Enter an amount, with at most 2 decimal places, or leave it empty.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="program-seats"/', $html);
    }

    public function test_a_price_in_another_currency_is_refused_on_its_field_in_the_servers_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('POST', '/api/v1/programs', 422, A::refusal('currencyRefused', 'This is not in the currency the organization charges in.', ['pricingLevels.0.nonmemberPrice' => 'A price in EUR.']));

        $sent = $this->from('/admin/programs/new')->post('/admin/programs', ['type' => 'class', 'name' => 'Safety class one', 'currency' => 'USD', 'pricingLevels' => [['nonmemberPrice' => '35']], 'idempotencyKey' => str_repeat('k', 20)]);

        $sent->assertRedirect('http://localhost/admin/programs/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $again = $this->get('/admin/programs/new');
        $again->assertSee('data-testid="programRefused"', false)->assertSee('This is not in the currency the organization charges in.');
        $again->assertSee('data-mh-record-changed', false)->assertSee('value="Safety class one"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="program-pricingLevels-0-nonmemberPrice"/', (string) $again->getContent());
        $again->assertSee('<div class="invalid-feedback" id="program-pricingLevels-0-nonmemberPrice-error">A price in EUR.</div>', false);
        $again->assertSee('value="35"', false);
    }

    public function test_the_program_page_is_its_form_filled_in_from_the_program_under_a_head_with_save_and_the_links_to_its_sections(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $page = $this->get('/admin/programs/'.A::id('members'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, 'programHead');
        $this->assertStringContainsString('<h1 class="page-title">Safety class one</h1>', $head);
        $this->assertStringContainsString('data-testid="stepping"', $head, 'The way back to the list stands in the head.');
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary btn-sm" form="programForm" id="programHeadSave" data-mh-record-save(="")? data-testid="save">Save</button>#', $head);
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/programs/'.A::id('members').'" data-mh-record-discard(="")? hidden(="")? data-mh-target="'.ShowProgram::WHOLE.'" data-testid="discard">Discard</a>#', $head);
        $this->assertMatchesRegularExpression('#<span class="mh-record-head__unsaved" role="status" data-mh-record-unsaved(="")? data-testid="unsavedChanges"></span>#', $head, 'The words are written into a live region as a field changes.');
        $moreAt = (int) strpos($head, 'data-testid="more"');
        $more = substr($head, $moreAt, (int) strpos($head, 'data-testid="save"') - $moreAt);
        $this->assertStringContainsString('<details class="dropdown mh-dropdown mh-dropdown--end" data-testid="more">', $head, 'More is the kit\'s dropdown button, its list at its right edge.');
        $this->assertStringContainsString('<summary class="btn btn-outline-primary btn-sm">More<svg', $more);
        $this->assertStringContainsString('<summary class="dropdown-item text-danger">Delete</summary>', $more, 'Delete is a line of the list that asks first.');
        $this->assertLessThan((int) strpos($more, 'data-testid="retireProgram"'), (int) strpos($more, '<hr class="dropdown-divider mh-record-head__narrow">'), 'A divider stands over Delete.');
        $this->assertStringContainsString('data-testid="retireProgram"', $more, 'Delete is in More.');
        $this->assertMatchesRegularExpression('#<a class="dropdown-item mh-record-head__narrow" href="http://localhost/admin/programs/'.A::id('members').'" data-mh-target="'.ShowProgram::WHOLE.'" data-mh-record-discard-item(="")? hidden(="")? data-testid="discardItem" aria-disabled="true" tabindex="-1">Discard changes</a>#', $more, 'On a narrow screen Discard changes is in More, disabled until a field changes.');
        $this->assertGreaterThan(0, $moreAt);
        foreach (['programDetails' => 'Details', 'programPrices' => 'Prices and seats', 'programRoster' => 'Roster and access', 'programDocumentsAndItems' => 'Documents and store items', 'programPay' => 'Instructor pay', 'programSessions' => 'Sessions'] as $id => $words) {
            $this->assertMatchesRegularExpression('#<a href="\#'.$id.'" id="'.$id.'Tab" role="tab" aria-controls="'.$id.'" aria-selected="(true|false)" data-mh-record-link="'.$id.'">'.$words.'<span class="mh-record-head__dot" data-mh-record-dot(="")? hidden(="")?>#', $head);
            $this->assertStringContainsString('<section class="mh-record-section" id="'.$id.'" aria-labelledby="'.$id.'Title" data-mh-record-section', $html);
        }
        $cards = [];
        foreach (['id="programRoster"', 'data-testid="rules"', 'data-testid="accessCard"', 'id="programDocumentsAndItems"', 'data-testid="programDocuments"', 'data-testid="programStoreItems"', 'id="programPay"'] as $mark) {
            $cards[] = (int) strpos($html, $mark);
        }
        $inOrder = array_values(array_unique(array_filter($cards)));
        sort($inOrder);
        $this->assertSame($inOrder, $cards, 'Roster and access holds Roster then Access overrides; Documents and store items holds Documents then Store items.');
        $this->assertStringContainsString('src="/assets/recordHead.js?v=', $html);
        $page->assertDontSee('/edit"', false)->assertDontSee('data-testid="editProgram"', false);
        $page->assertSee('Changes reach every session of it, but scheduled sessions keep their access and registered people their seat and price.');
        $this->assertStringContainsString('action="http://localhost/admin/programs/'.A::id('members').'" enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::PROGRAM_TAG).'">', $html);
        $this->assertStringContainsString('name="name" value="Safety class one"', $html);
        $this->assertStringContainsString("How to use the sample machine safely.\nBring closed shoes.\n</textarea>", $html);
        $this->assertMatchesRegularExpression('/name="pricingLevels\[0\]\[memberPrice\]"\s+value="0.00"/', $html, 'Free is zero.');
        $this->assertMatchesRegularExpression('/name="pricingLevels\[0\]\[nonmemberPrice\]"\s+value=""/', $html, 'A price not set is empty.');
        $this->assertStringContainsString('name="lengthMinutes" value="120"', $html);
        $this->assertMatchesRegularExpression('/name="pricingLevels\[0\]\[limit\]"\s+value="6"/', $html, 'With one level, its Seats are the program\'s.');
        $this->assertStringContainsString('name="whoCanCome[audience]" value="members" checked', $html);
        $this->assertStringNotContainsString('name="agreementsAsked"', $html, 'A program asks nothing of the place\'s agreements: every class asks them.');
        $page->assertDontSee('data-testid="classes"', false);
    }

    public function test_a_program_opened_from_the_list_steps_through_it_with_the_same_search_filters_and_order_and_one_opened_directly_offers_back_alone(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'events.demand.view']);
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members'));
        $path = $this->programPath('members').'/neighbors';
        $this->api->respond('GET', $path, 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Lathe basics'], 'next' => null,
            'place' => 12, 'totalSize' => 143, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/programs?search=safety&needsTeacher=yes&sort=-name&cursor=pageTwo';

        $html = (string) $this->get('/admin/programs/'.A::id('members').'?'.ListUrl::FIELD.'='.rawurlencode($from))->assertOk()->getContent();
        $direct = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $this->assertSame([['search' => 'safety', 'needsTeacher' => 'true', 'sort' => '-name']], array_column($this->api->callsTo('GET', $path), 'query'), 'The neighbors are asked with the list\'s search, filters and order, and no page; a page opened directly asks nothing.');
        $steps = self::between(InPlace::part($html, 'programHead'), 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('href="'.e($from).'" title="Back to the list" data-testid="back"', $steps, 'Back to the list as it stands.');
        $this->assertStringContainsString('href="http://localhost/admin/programs/'.A::id('before').'?'.ListUrl::FIELD.'='.rawurlencode($from).'" rel="prev"', $steps);
        $this->assertStringContainsString('Previous result: Lathe basics', $steps);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next">', $steps, 'At the end Next is drawn disabled.');
        $this->assertStringContainsString('data-testid="place">12 of 143</span>', $steps);
        $this->assertStringContainsString('action="http://localhost/admin/programs/'.A::id('members').'?'.ListUrl::FIELD.'='.rawurlencode($from).'" enctype="multipart/form-data"', $html, 'A save keeps the place in the list.');
        $alone = self::between(InPlace::part($direct, 'programHead'), 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('href="http://localhost/admin/programs" title="Back to the list" data-testid="back"', $alone);
        $this->assertStringNotContainsString('data-testid="previous"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_the_program_page_draws_what_it_grants_refreshes_and_requires_as_pills(): void
    {
        $this->signInHolding([self::VIEW, 'certifications.certification.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', [
            'grantedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']],
            'refreshedCertifications' => [['id' => A::id('engraver'), 'etag' => '"rf0c8ed556047309a13f4cd0623b4cbe6"', 'name' => 'Engraver']],
            'requiredCertifications' => [['id' => A::id('shop'), 'etag' => '"r21d9735606301833a353826007535430"', 'name' => 'Shop safety']],
        ]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $grants = self::line($html, 'programGrants');
        $this->assertStringContainsString('<input type="hidden" name="grantedCertificationIds[]" value="'.A::id('laser').'"', $grants);
        $this->assertStringContainsString('data-mh-pill-name>Laser engraver</span>', $grants);
        $this->assertStringContainsString('<input type="hidden" name="requiredCertificationIds[]" value="'.A::id('shop').'"', self::line($html, 'programRequires'));
        $refreshes = self::line($html, 'programRefreshes');
        $this->assertStringContainsString('<legend class="form-label">Refreshes certifications</legend>', $refreshes);
        $this->assertStringContainsString('<input type="hidden" name="refreshedCertificationIds[]" value="'.A::id('engraver').'"', $refreshes);
        $this->assertStringContainsString('data-mh-pill-name>Engraver</span>', $refreshes);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certifications'), 'The lines read no list when the page opens.');
    }

    public function test_the_about_card_draws_its_four_lines_in_order_each_none_until_something_is_added(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certification.view', 'certifications.certification.edit', 'documents.document.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $about = self::between($html, 'data-testid="description"', 'data-testid="programDates"');
        $at = 0;
        foreach ([
            'programCategories' => ['Categories', '+ Add a category', '/admin/picks/categories'],
            'programRequires' => ['Prerequisites', '+ Add a prerequisite', '/admin/picks/certifications'],
            'programGrants' => ['Grants certifications', '+ Add a certification', '/admin/picks/certifications'],
        ] as $testid => [$label, $add, $search]) {
            $found = strpos($about, 'data-testid="'.$testid.'"');
            $this->assertIsInt($found, $testid.' stands in About it.');
            $this->assertGreaterThan($at, $found, $testid.' stands after the line before it.');
            $at = $found;
            $line = self::line($html, $testid);
            $this->assertStringContainsString('<legend class="form-label">'.$label.'</legend>', $line);
            $this->assertMatchesRegularExpression('#data-mh-pills-none\s*>None</p>#', $line, 'An empty line reads None.');
            $this->assertStringContainsString('data-mh-combobox-source="http://localhost'.$search.'"', $line);
            $this->assertStringContainsString('formnovalidate data-mh-pills-add aria-expanded="false"', $line);
            $this->assertStringContainsString('>'.$add.'</button>', $line);
        }
        $this->assertStringContainsString('Certifications a person must hold to register.', self::line($html, 'programRequires'));
        $this->assertStringContainsString('Completing a class of it grants these.', self::line($html, 'programGrants'));
        $this->assertStringContainsString('src="/assets/pillsField.js?v=', $html);
        $side = self::between($html, 'data-testid="pictureCard"', 'id="programPrices"');
        $this->assertLessThan((int) strpos($side, 'data-testid="attend"'), (int) strpos($side, 'data-testid="programPictureFields"'), 'Picture stands above Who can attend.');
    }

    public function test_the_edit_form_sends_a_line_of_certifications_only_where_its_pills_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['grantedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']]]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $this->assertStringContainsString('name="drawn[grantedCertificationIds]" value="'.A::id('laser').'"', $html);
        $this->assertStringContainsString('name="drawn[requiredCertificationIds]" value=""', $html);
        $this->assertStringContainsString('data-mh-pill-remove aria-label="Remove Laser engraver"', self::line($html, 'programGrants'));
        $this->assertStringContainsString('value="remove grantedCertificationIds '.A::id('laser').'"', self::line($html, 'programGrants'), 'With script off the remove mark is a button of the form.');

        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $edited = self::edited([]);
        $edited['drawn'] = [...$edited['drawn'], 'grantedCertificationIds' => A::id('laser'), 'requiredCertificationIds' => ''];
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, 'grantedCertificationIds' => [A::id('laser')], 'requiredCertificationIds' => [A::id('shop')], Pills::NAMES => ['grantedCertificationIds' => [A::id('laser') => 'Laser engraver'], 'requiredCertificationIds' => [A::id('shop') => 'Shop safety']]]);
        $this->assertSame([['requiredCertificationIds' => [A::id('shop')]]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'), 'The ids are sent as before, and the pills\' names are not.');
    }

    public function test_refreshes_certifications_is_sent_where_its_pills_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['refreshedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']]]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $this->assertStringContainsString('name="drawn[refreshedCertificationIds]" value="'.A::id('laser').'"', $html);
        $this->assertStringContainsString('data-mh-pill-remove aria-label="Remove Laser engraver"', self::line($html, 'programRefreshes'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $edited = self::edited([]);
        $edited['drawn'] = [...$edited['drawn'], 'refreshedCertificationIds' => A::id('laser')];
        $this->patch('/admin/programs/'.A::id('two'), [...$edited, 'refreshedCertificationIds' => [A::id('laser'), A::id('shop')], Pills::NAMES => ['refreshedCertificationIds' => [A::id('laser') => 'Laser engraver', A::id('shop') => 'Shop safety']]]);
        $this->assertSame([['refreshedCertificationIds' => [A::id('laser'), A::id('shop')]]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'));
    }

    public function test_refreshes_certifications_is_drawn_without_controls_for_an_admin_who_may_not_manage_certifications(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certification.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['refreshedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']]]));
        $closed = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();
        $line = self::line($closed, 'programRefreshes');
        $this->assertStringContainsString(NoPermission::WORDS, $line);
        $this->assertStringContainsString('<input type="hidden" name="refreshedCertificationIds[]" value="'.A::id('laser').'" disabled>', $line, 'Its pill sends nothing.');
        $this->assertStringNotContainsString('name="drawn[refreshedCertificationIds]"', $closed);
    }

    public function test_with_script_off_a_remove_mark_draws_the_form_again_without_its_pill_and_an_add_comes_back_through_the_search_page(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certification.view']);
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members', ['requiredCertifications' => [['id' => A::id('shop'), 'etag' => '"r21d9735606301833a353826007535430"', 'name' => 'Shop safety']]]));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver')]));
        $page = 'http://localhost/admin/programs/'.A::id('members');
        $typed = [...self::edited(['name' => 'Typed name']), 'requiredCertificationIds' => [A::id('shop')], Pills::SHAPES => ['requiredCertificationIds' => json_encode(Pills::plainShape('requiredCertificationIds'))], Pills::NAMES => ['requiredCertificationIds' => [A::id('shop') => 'Shop safety']]];

        $this->from($page)->patch($page, [...$typed, Pills::FIELD => 'remove requiredCertificationIds '.A::id('shop')])->assertRedirect($page);
        $removed = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();
        $this->assertStringNotContainsString('Shop safety', self::line($removed, 'programRequires'), 'The pill is gone.');
        $this->assertStringContainsString('value="Typed name"', $removed, 'What was typed is kept.');

        $this->from($page)->patch($page, [...$typed, Pills::FIELD => 'add requiredCertificationIds certifications'])->assertRedirect('/admin/picks/certifications?for=requiredCertificationIds');
        $search = $this->get('/admin/picks/certifications?for=requiredCertificationIds')->assertOk();
        $search->assertSee('Back to the form');
        $link = 'http://localhost/admin/picks/add?id='.A::id('laser').'&amp;name=Laser%20engraver';
        $search->assertSee($link, false);
        $this->get('/admin/picks/add?id='.A::id('laser').'&name=Laser%20engraver')->assertRedirect($page);
        $added = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();
        $line = self::line($added, 'programRequires');
        $this->assertStringContainsString('<input type="hidden" name="requiredCertificationIds[]" value="'.A::id('shop').'"', $line);
        $this->assertStringContainsString('<input type="hidden" name="requiredCertificationIds[]" value="'.A::id('laser').'"', $line);
        $this->assertStringContainsString('data-mh-pill-name>Laser engraver</span>', $line);
        $this->assertStringContainsString('value="Typed name"', $added, 'What was typed is kept across the search page.');
        $this->assertSame([], $this->api->callsTo('PATCH', $this->programPath('members')), 'Nothing is saved before Save.');
    }

    public function test_an_admin_who_may_see_no_certification_is_drawn_both_lines_with_no_pill_and_the_add_control_disabled(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['grantedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']]]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();

        foreach (['programGrants', 'programRequires'] as $testid) {
            $line = self::line($html, $testid);
            $this->assertStringContainsString(NoPermission::WORDS, $line);
            $this->assertMatchesRegularExpression('#formnovalidate data-mh-pills-add aria-expanded="false" aria-controls="[^"]+" disabled#', $line, 'The add control is drawn disabled.');
            $this->assertStringNotContainsString('data-mh-pill=', $line);
        }
        $this->assertStringNotContainsString('Laser engraver', $html);
        $this->assertStringNotContainsString('name="drawn[grantedCertificationIds]"', $html);
        $this->assertStringNotContainsString('name="drawn[requiredCertificationIds]"', $html);
    }

    public function test_an_admin_who_may_not_manage_certifications_has_what_a_program_grants_drawn_without_controls_and_a_refusal_is_shown_at_its_line(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'certifications.certification.view']);
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members', ['grantedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']]]));
        $this->api->respond('PATCH', $this->programPath('members'), 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['requiredCertificationIds' => 'A program does not require a certification it grants.']));

        $this->from('/admin/programs/'.A::id('members'))->patch('/admin/programs/'.A::id('members'), [...self::edited([]), 'requiredCertificationIds' => [A::id('shop')], 'drawn' => [...self::edited([])['drawn'], 'requiredCertificationIds' => '']]);
        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();

        $grants = self::line($html, 'programGrants');
        $this->assertStringContainsString(NoPermission::WORDS, $grants);
        $this->assertStringContainsString('<input type="hidden" name="grantedCertificationIds[]" value="'.A::id('laser').'" disabled>', $grants, 'Its pill sends nothing.');
        $this->assertStringNotContainsString('data-mh-pill-remove', $grants);
        $this->assertStringNotContainsString('name="drawn[grantedCertificationIds]"', $html);
        $this->assertStringContainsString('A program does not require a certification it grants.', self::line($html, 'programRequires'));
    }

    public function test_the_edit_form_draws_who_can_come_as_one_section_of_rows_of_one_type_with_the_categories(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['categories' => [['id' => A::id('sewing'), 'etag' => '"rdffc9dc176fdf5ebf3ff9ecbefcc112b"', 'name' => 'Sewing']]]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();

        $start = (int) strpos($html, 'data-testid="programWhoCanCome"');
        $section = substr($html, $start, (int) strpos($html, 'data-testid="programRosterType"', $start) - $start);
        $this->assertStringContainsString('<legend class="form-label">Who can attend</legend>', $html);
        $this->assertSame(7, substr_count($html, '<fieldset class="mh-choices'), 'One row for who it is for, one for each band, the roster and its scope, and how people register.');
        foreach (['Audience', 'Under 13', '13 to 17', '18 and over'] as $row) {
            $this->assertStringContainsString('<legend class="form-label">'.$row.'</legend>', $section);
        }
        $this->assertStringContainsString('<span>Everyone</span>', $section);
        $this->assertStringContainsString('name="whoCanCome[audience]" value="members" checked', $section);
        $this->assertStringContainsString('name="whoCanCome[ageLines][1][line]" value="withGuardian" checked', $section);
        $this->assertStringContainsString('<input type="hidden" name="whoCanCome[ageLines][1][fromAge]" value="13">', $section);
        $this->assertStringContainsString('name="whoCanComeDrawn" value="members 0:notAtAll 13:withGuardian 18:alone"', $html);
        $withoutTax = (string) preg_replace('#<div data-testid="programTaxClassFields">.*?data-testid="programTaxClassesNote">[^<]*</div>\s*</div>#s', '', $html, -1, $cut);
        $withoutTax = (string) preg_replace('#<select class="form-select mh-time-before__unit".*?</select>#s', '', $withoutTax, -1, $unitCut);
        $this->assertSame([1, 3], [$cut, $unitCut], 'The tax class fields and the three units of a time before the start, the only dropdowns, are cut out.');
        $this->assertStringNotContainsString('<select', $withoutTax, 'No dropdown.');
        $this->assertStringContainsString('<input type="hidden" name="categoryIds[]" value="'.A::id('sewing').'"', self::line($html, 'programCategories'));
        $this->assertStringNotContainsString('Woodworking', $html, 'A category the program does not name is not drawn.');
        $this->assertStringNotContainsString('name="agreementsAsked"', $html, 'Nothing of the place\'s agreements: every class asks them.');
        $this->assertStringNotContainsString('/ageLines', $html, 'No save of its own for the age lines.');
    }

    public function test_without_the_organizations_currency_no_price_can_be_typed_and_a_price_left_as_drawn_is_not_judged(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->signInSessionId, [self::VIEW, ...self::MANAGE], self::ACCOUNT_NAME, self::ACCOUNT_ADDRESS));
        $this->api->respond('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'The member system cannot answer now.'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));

        $form = (string) $this->get('/admin/programs/new')->getContent();
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited(['name' => 'Renamed']), 'currency' => '']);
        $this->from('/admin/programs/new')->post('/admin/programs', ['type' => 'class', 'name' => 'Sample', 'currency' => '', 'pricingLevels' => [['memberPrice' => '5']], 'idempotencyKey' => str_repeat('k', 20)])
            ->assertRedirect('http://localhost/admin/programs/new');

        $this->assertStringContainsString('data-testid="noCurrency"', $form);
        $this->assertMatchesRegularExpression('/id="program-pricingLevels-__place__-memberPrice" name="pricingLevels\[__place__\]\[memberPrice\]"\s+value=""\s+autocomplete="off"\s+readonly/', $form);
        $this->assertSame(['name' => 'Renamed'], $this->api->callsTo('PATCH', $this->programPath('two'))[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs'));
        $this->get('/admin/programs/new')->assertSee('so a price cannot be sent now');
    }

    public function test_who_can_come_and_the_categories_are_saved_with_the_rest_of_the_form_and_only_where_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $drawn = 'members 0:notAtAll 13:withGuardian 18:alone';
        $group = ['audience' => 'members', 'ageLines' => [['fromAge' => '0', 'line' => 'notAtAll'], ['fromAge' => '13', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone']]];
        $kept = [...self::edited([]), 'whoCanCome' => $group, 'whoCanComeDrawn' => $drawn, 'categoryIds' => [A::id('sewing')]];
        $kept['drawn'] = [...$kept['drawn'], 'categoryIds' => A::id('sewing')];

        $this->patch('/admin/programs/'.A::id('two'), $kept)->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->patch('/admin/programs/'.A::id('two'), [...$kept, 'whoCanCome' => [...$group, 'audience' => 'everyone', 'ageLines' => [...array_slice($group['ageLines'], 0, 1), ['fromAge' => '13', 'line' => 'alone'], $group['ageLines'][2]]], 'categoryIds' => [A::id('woodwork'), A::id('sewing')]]);

        $this->assertSame([[
            'categoryIds' => [A::id('woodwork'), A::id('sewing')],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 13, 'line' => 'alone'], ['fromAge' => 18, 'line' => 'alone']]],
        ]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'));
    }

    public function test_the_group_reviews_follows_the_setting_where_the_program_states_none_showing_its_value_disabled(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, PermissionKey::SystemSettingView->value]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $page = $this->get('/admin/programs/'.A::id('members'));
        $html = (string) $page->getContent();

        $group = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="programReviews"]');
        $this->assertNotNull($group);
        $this->assertSame('Reviews', trim((string) $group->querySelector('legend')?->textContent));
        $page->assertSeeInOrder(['Who can attend', 'Reviews', 'Set on the Session settings page; switch it off to set this program\'s own.', 'Use the organization\'s settings', 'Ask attendees for a review']);
        $this->assertTrue($group->querySelector('#program-reviewsFollowOrganizationSettings')?->hasAttribute('checked'), 'A program whose read leaves it out follows the setting.');
        $this->assertNotNull($group->querySelector('fieldset[disabled][data-mh-enabled-when="reviewsFollowOrganizationSettings:"]'), 'The switch below is disabled while it follows, and the script enables it when it is turned off.');
        $this->assertTrue($group->querySelector('input[type="checkbox"][name="reviewsAsked"]')?->hasAttribute('checked'), 'It shows the setting\'s value.');
        $this->assertStringContainsString('<input type="hidden" name="drawn[reviewsAsked]" value="">', $html);
    }

    public function test_a_program_that_states_its_own_draws_the_switch_off_and_its_own_answer_enabled(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, PermissionKey::SystemSettingView->value]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['reviewsAsked' => false]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->getContent();

        $group = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="programReviews"]');
        $this->assertNotNull($group);
        $this->assertFalse($group->querySelector('#program-reviewsFollowOrganizationSettings')?->hasAttribute('checked'));
        $this->assertNull($group->querySelector('fieldset[disabled]'), 'Its own answer can be switched.');
        $this->assertFalse($group->querySelector('input[type="checkbox"][name="reviewsAsked"]')?->hasAttribute('checked'));
        $this->assertStringContainsString('<input type="hidden" name="drawn[reviewsAsked]" value="0">', $html);
    }

    public function test_a_new_program_following_leaves_reviews_out_and_one_switched_off_sends_its_own(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        $typed = ['type' => 'class', 'name' => 'Safety class one', 'description' => '', 'currency' => 'USD', 'pricingLevels' => [['memberPrice' => '0']], 'lengthMinutes' => '', 'seats' => ''];

        $this->post('/admin/programs', [...$typed, 'reviewsFollowOrganizationSettings' => '1', 'reviewsAsked' => '0', 'idempotencyKey' => str_repeat('k', 20)]);
        $this->post('/admin/programs', [...$typed, 'reviewsFollowOrganizationSettings' => '0', 'reviewsAsked' => '0', 'idempotencyKey' => str_repeat('m', 20)]);

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body');
        $this->assertCount(2, $bodies);
        $this->assertArrayNotHasKey('reviewsAsked', (array) $bodies[0], 'Following, it is left out, so the program follows the setting.');
        $this->assertFalse($bodies[1]['reviewsAsked'] ?? null);
    }

    public function test_a_change_switched_to_the_setting_sends_null_and_one_of_its_own_sends_it_where_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $drawn = [...self::edited([])['drawn'], 'reviewsAsked' => '0'];

        $this->patch('/admin/programs/'.A::id('two'), [...self::edited([]), 'reviewsFollowOrganizationSettings' => '0', 'reviewsAsked' => '0', 'drawn' => $drawn])->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited([]), 'reviewsFollowOrganizationSettings' => '0', 'reviewsAsked' => '1', 'drawn' => $drawn]);
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited([]), 'reviewsFollowOrganizationSettings' => '1', 'drawn' => $drawn]);

        $this->assertSame([['reviewsAsked' => true], ['reviewsAsked' => null]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'));
    }

    public function test_a_line_for_an_age_that_starts_no_band_is_refused_on_its_own_row_of_the_edit_form_in_the_servers_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('PATCH', $this->programPath('members'), 422, A::refusal('ageBandUnknown', 'No age group starts at 13. The groups start at 0, 16.', ['whoCanCome.ageLines.1.fromAge' => 'No age group starts at 13.']));

        $this->from('/admin/programs/'.A::id('members'))->patch('/admin/programs/'.A::id('members'), [...self::edited([]), 'whoCanCome' => ['audience' => 'members', 'ageLines' => [
            ['fromAge' => '0', 'line' => 'notAtAll'], ['fromAge' => '13', 'line' => 'alone'], ['fromAge' => '18', 'line' => 'alone'],
        ]]])->assertRedirect('http://localhost/admin/programs/'.A::id('members'));
        $page = $this->get('/admin/programs/'.A::id('members'));

        $html = (string) $page->getContent();
        $page->assertSee('No age group starts at 13. The groups start at 0, 16.');
        $this->assertStringContainsString('<div class="invalid-feedback d-block mb-3">No age group starts at 13.</div>', $html);
        $this->assertStringContainsString('name="whoCanCome[ageLines][1][line]" value="alone" checked', $html, 'The row is drawn as it was sent.');
    }

    public function test_the_head_says_the_program_is_scheduled_with_its_next_sessions_day_and_how_many_are_coming(): void
    {
        $this->signInHolding([self::VIEW, 'events.session.view']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', [
            'nextSession' => ['id' => A::id('next'), 'etag' => '"rbb6b957ab1279369d9917122652aea8f"', 'title' => 'Safety class one', 'startsAt' => '2030-02-14T15:00:00Z'],
            'lastSession' => ['id' => A::id('last'), 'etag' => '"rbb6b957ab1279369d9917122652aea8f"', 'title' => 'Safety class one', 'startsAt' => '2030-01-10T15:00:00Z'],
            'instructorCount' => 1, 'pricingLevels' => PricingLevelAnswers::one(['amount' => 0, 'currency' => 'USD'], ['amount' => 3500, 'currency' => 'USD'], null),
            'grantedCertifications' => [['id' => A::id('laser'), 'etag' => '"r3c04e98cfca96611055d87fdeb85e8b5"', 'name' => 'Laser engraver']],
        ]));
        $this->api->respond('GET', $this->programPath('members').'/sessions', 200, A::list([SessionsScreenTestCase::managed(['state' => 'published'], ['program' => ['id' => A::id('members'), 'etag' => '"rbb6b957ab1279369d9917122652aea8f"', 'name' => 'Safety class one']])]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();

        $head = InPlace::part($html, 'programHead');
        $this->assertStringContainsString('data-testid="scheduled">Scheduled</span>', $head);
        $this->assertStringContainsString('data-testid="programNext">Next session Thu 14 Feb 2030</span>', $head);
        $this->assertStringContainsString('data-testid="programComing">1 coming</span>', $head);
    }

    public function test_a_program_with_no_session_coming_says_so_in_its_head(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $head = InPlace::part((string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent(), 'programHead');

        $this->assertStringContainsString('data-testid="scheduled">Not scheduled</span>', $head);
        $this->assertStringContainsString('data-testid="programNext">No session scheduled</span>', $head);
    }

    public function test_the_program_page_lists_its_coming_sessions_and_schedule_a_session_leads_to_the_new_sessions_page_with_the_program_chosen(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'events.session.view', 'events.sessionPublisher.view', 'events.session.cancel', 'events.session.create', 'events.session.edit', 'events.session.edit', 'events.session.publish', 'events.session.repeat', 'events.sessionArea.view', 'events.sessionChangeRequestList.view', 'events.sessionPublisher.edit']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/sessions', 200, A::list([SessionsScreenTestCase::managed(['state' => 'published'], ['program' => ['id' => A::id('members'), 'etag' => '"rbb6b957ab1279369d9917122652aea8f"', 'name' => 'Safety class one']])]));

        $page = $this->get('/admin/programs/'.A::id('members'));

        $page->assertSee('data-testid="classes"', false)->assertSee('href="http://localhost/admin/sessions/'.'EventEve'.'"', false);
        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/organization',
            'GET /api/v1/programs/membersx include',
            'GET /api/v1/programs/membersx/instructors limit,returnTotalSize',
            'GET /api/v1/rosterTypes limit',
            'GET /api/v1/profileFields limit',
            'GET /api/v1/documents limit',
            'GET /api/v1/sessions limit,programId,returnTotalSize,state,until',
        ], $this->callsMade(), 'The page opens with eight calls: the coming sessions come with the program, the past sessions are read with the rest, and its lines of pills read nothing.');
        $page->assertSee('href="http://localhost/admin/sessions/new?program='.A::id('members').'" data-testid="scheduleClass">Schedule a session</a>', false);
        $this->assertSame('sessions', $this->api->callsTo('GET', $this->programPath('members'))[0]['query']['include'] ?? null, 'The coming sessions come with the program.');
        $this->assertSame([], $this->api->callsTo('GET', $this->programPath('members').'/sessions'), 'No list of the coming sessions is read.');
    }

    public function test_the_edit_form_is_drawn_from_the_program_and_sends_only_what_was_typed_otherwise(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));

        $page = 'http://localhost/admin/programs/'.A::id('two');
        $form = $this->get('/admin/programs/'.A::id('two'));
        $saved = $this->call('PATCH', $page, self::edited(['seats' => '10'], ['nonmemberPrice' => '', 'materialsFee' => '0']), [], [], InPlace::pressed(ShowProgram::WHOLE, $page));

        self::assertAdminPage($form);
        $this->assertMatchesRegularExpression('/name="pricingLevels\[0\]\[memberPrice\]"\s+value="20.00"/', (string) $form->getContent());
        $form->assertSee('name="drawn[lengthMinutes]" value="90"', false);
        $form->assertSee('scheduled sessions keep their access and registered people their seat and price.')->assertSee('<legend class="form-label">Pricing levels and seats, in USD</legend>', false)->assertDontSee('Default prices')->assertDontSee('no default');
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->get($page, InPlace::read(ShowProgram::WHOLE))->assertOk()->assertSee('data-mh-notice data-testid="done">Program saved</div>', false);
        $this->assertSame([
            'pricingLevels' => [['id' => PricingLevelAnswers::ID, 'memberPrice' => ['amount' => 2000, 'currency' => 'USD'], 'materialsFee' => ['amount' => 0, 'currency' => 'USD']]],
            'seats' => 10,
        ], $this->api->callsTo('PATCH', $this->programPath('two'))[0]['body'], 'An emptied price takes the default away; zero is free.');
    }

    public function test_a_program_with_two_pricing_levels_sends_them_whole_keeping_the_first_by_its_id(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));

        $edited = self::edited([], ['name' => 'Regular']);
        $edited['pricingLevels'][] = [self::ROW_ID => '', 'name' => 'VIP', 'description' => 'With a kit to take home.', 'memberPrice' => '40', 'nonmemberPrice' => '', 'materialsFee' => '', 'limit' => '4'];
        $this->patch('/admin/programs/'.A::id('two'), $edited, self::FROM_MODAL)->assertNoContent();

        $this->assertSame(['pricingLevels' => [
            ['id' => PricingLevelAnswers::ID, 'name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 3500, 'currency' => 'USD'], 'materialsFee' => ['amount' => 1500, 'currency' => 'USD']],
            ['name' => 'VIP', 'description' => 'With a kit to take home.', 'limit' => 4, 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']],
        ]], $this->api->callsTo('PATCH', $this->programPath('two'))[0]['body'], 'A row with an id keeps that level; a row with none is new.');

        $emptied = self::edited(['pricingLevelsDrawn' => '1']);
        unset($emptied['pricingLevels']);
        $this->patch('/admin/programs/'.A::id('two'), $emptied);
        $this->assertSame('Keep one pricing level at least.', session('admin.refusal')['fields']['pricingLevels'] ?? null, 'A list left with no rows is refused.');
        $this->assertCount(1, $this->api->callsTo('PATCH', $this->programPath('two')));
    }

    public function test_the_seats_stand_in_the_levels_table_the_one_rows_number_the_programs_and_a_total_row_with_several(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $limited = [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Regular', ['amount' => 2000, 'currency' => 'USD'], null, null, ['limit' => 8]),
            PricingLevelAnswers::level('Leveel02', 'VIP', ['amount' => 4000, 'currency' => 'USD']),
        ];
        $this->api->fallback('GET', $this->programPath('whole'), 200, self::program('whole'));
        $noSeats = static fn (array $program): array => array_diff_key($program, ['seats' => true]);
        foreach (['whole', 'each', 'none'] as $word) {
            $this->api->fallback('GET', $this->programPath($word).'/instructors', 200, A::list([]));
        }
        $this->api->fallback('GET', $this->programPath('each'), 200, $noSeats(self::program('each', ['pricingLevels' => $limited])));
        $this->api->fallback('GET', $this->programPath('none'), 200, $noSeats(self::program('none')));

        $whole = (string) $this->get('/admin/programs/'.A::id('whole'))->getContent();
        $each = (string) $this->get('/admin/programs/'.A::id('each'))->getContent();
        $none = (string) $this->get('/admin/programs/'.A::id('none'))->getContent();

        $this->assertStringContainsString('<legend class="form-label">Pricing levels and seats, in USD</legend>', $whole);
        $this->assertStringContainsString('Seats are the people who attend, never the instructor.', $whole);
        $this->assertStringNotContainsString('name="seatLimit"', $whole, 'No select of how seats are limited.');
        $this->assertMatchesRegularExpression('#name="pricingLevels\[0\]\[noLimit\]" value="1"\s*data-mh-seats-switch#', $whole, 'With one level its switch is off: the program has a number.');
        $this->assertMatchesRegularExpression('#name="pricingLevels\[0\]\[limit\]" value="6"#', $whole, 'With one level, the row\'s number is the program\'s.');
        $this->assertMatchesRegularExpression('#<tr data-mh-seats-total data-testid="totalSeats"\s+hidden\s*>#', $whole, 'With one level the total row is not shown.');
        $this->assertMatchesRegularExpression('#name="pricingLevels\[0\]\[noLimit\]" value="1"\s+checked\s*data-mh-seats-switch#', $none, 'With no number, the switch reads No limit, on.');
        $this->assertMatchesRegularExpression('#data-mh-shown-when="pricingLevels\[0\]\[noLimit\]:" hidden>\s*<div[^>]*>\s*<label[^>]*>Seats at this level</label>#', $none, 'Its number is drawn hidden while it is on.');
        $this->assertMatchesRegularExpression('#name="pricingLevels\[0\]\[limit\]" value="8"#', $each);
        $this->assertMatchesRegularExpression('#name="pricingLevels\[1\]\[noLimit\]" value="1"\s+checked\s*data-mh-seats-switch#', $each);
        $this->assertMatchesRegularExpression('#<tr data-mh-seats-total data-testid="totalSeats"\s*>\s*<th scope="row" colspan="4">Total seats, all levels together</th>#', $each, 'With several levels the total row is shown under them.');
        $this->assertMatchesRegularExpression('#name="seatsNoLimit" value="1"\s+checked#', $each, 'The total reads No limit while the levels hold the numbers.');
        $this->assertStringContainsString('data-testid="totalSeatsWords" hidden>8 and no limit</span>', $each, 'The words the script shows in its place.');
    }

    public function test_the_one_rows_number_is_sent_as_the_programs_seats_and_its_switch_on_sends_none(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->fallback('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $total = ['seatsNoLimit' => '1', 'seats' => ''];

        foreach ([['noLimit' => '0', 'limit' => '5'], ['noLimit' => '1', 'limit' => '5']] as $level) {
            $this->patch('/admin/programs/'.A::id('two'), self::edited($total, $level), self::FROM_MODAL)->assertNoContent();
        }

        $this->assertSame([['seats' => 5], ['seats' => null]], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'), 'The one row\'s number is the program\'s, its level left with none; its switch on sends no limit.');
    }

    public function test_a_program_with_two_pricing_levels_shows_each_by_name_and_its_list_says_from_the_lowest(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $levels = [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Regular', ['amount' => 2000, 'currency' => 'USD']),
            PricingLevelAnswers::level('Leveel02', 'VIP', ['amount' => 4000, 'currency' => 'USD']),
        ];
        $this->api->fallback('GET', $this->programPath('two'), 200, ['etag' => '"r3db048a626795ff6b24aecf2e593449a"', ...self::twoPrices('two'), 'pricingLevels' => $levels]);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([['etag' => '"r3db048a626795ff6b24aecf2e593449a"', ...self::twoPrices('two'), 'pricingLevels' => $levels]]));

        $this->get('/admin/programs/'.A::id('two'))->assertOk()->assertSeeInOrder(['name="pricingLevels[0][name]" value="Regular"', 'name="pricingLevels[1][name]" value="VIP"'], false);
        $this->get('/admin/programs')->assertOk()->assertSee('From $20.00');
    }

    public function test_an_edit_with_nothing_changed_calls_nothing_and_an_emptied_description_is_sent_empty(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));

        $this->patch('/admin/programs/'.A::id('two'), self::edited(['description' => "How to use the sample machine safely.\r\nBring closed shoes.\r\n"]))
            ->assertRedirect('http://localhost/admin/programs/'.A::id('two'))->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->assertSame([], $this->api->callsTo('PATCH', $this->programPath('two')));

        $this->api->respond('PATCH', $this->programPath('two'), 200, ['etag' => '"r3db048a626795ff6b24aecf2e593449a"', ...self::twoPrices('two'), 'description' => '']);
        $this->patch('/admin/programs/'.A::id('two'), self::edited(['description' => '']))
            ->assertRedirect('http://localhost/admin/programs/'.A::id('two'));

        $this->assertSame([['description' => '']], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'), 'An emptied description takes it away.');
    }

    public function test_retiring_a_program_asks_first_and_its_page_then_says_it_is_retired(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('DELETE', $this->programPath('members'), 200, self::program('members', ['retiredAt' => A::MOMENT]));
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['retiredAt' => A::MOMENT]));

        $this->from('/admin/programs/'.A::id('members'))->delete('/admin/programs/'.A::id('members'), ['etag' => self::PROGRAM_TAG])
            ->assertRedirect('http://localhost/admin/programs/'.A::id('members'))->assertSessionMissing(AdminFeedback::DONE);
        $page = $this->get('/admin/programs/'.A::id('members'));

        $this->assertCount(1, $this->api->callsTo('DELETE', $this->programPath('members')));
        self::assertAdminPage($page);
        $page->assertSee('data-testid="retired"', false)->assertSee('It is offered to no new session.')->assertDontSee('data-testid="retireProgram"', false);
    }

    public function test_a_program_the_api_does_not_give_is_its_refusal_in_the_servers_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('nobody'), 404, A::refusal('notFound', 'There is no such program.'));

        $page = $this->get('/admin/programs/'.A::id('nobody'));

        $page->assertStatus(404)->assertSee('There is no such program.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_the_programs_pages_open_only_for_a_person_whose_role_reads_programs_though_the_api_gives_them_programs(): void
    {
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program('members')]));
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members'));

        foreach (['', '/'.A::id('members'), '/'.A::id('members').'/instructors/new'] as $page) {
            $this->signInHolding(['members.websiteDirectory.view']);
            $refused = $this->get('/admin/programs'.$page);

            self::assertAdminPage($refused, 403);
            $refused->assertSee('data-code="permissionMissing"', false)->assertSee('<code>'.self::VIEW.'</code>', false)->assertDontSee('Safety class one');
        }
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/programs'), ...$this->api->callsTo('GET', $this->programPath('members'))], 'No page asks for what it would not draw.');
    }

    public function test_an_admin_whose_roles_powers_have_lapsed_is_led_to_the_second_factor_and_never_shown_the_shorter_list(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->signInSessionId, [self::VIEW]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program('members')]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $refused = $this->get('/admin/programs');

        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('data-testid="confirmDialog"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'));
    }

    public function test_a_program_page_whose_roles_powers_have_lapsed_draws_the_refusal_in_place_of_its_classes_card_and_reads_no_event(): void
    {
        // The page asks for the role that reads every program before the classes card asks for the one that
        // reads every session, so where the role's powers are not live the whole page, card and all, is refused.
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->signInSessionId, [self::VIEW, PermissionKey::EventsSessionView->value, PermissionKey::EventsSessionPublisherView->value]));
        $this->api->fallback('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        $refused = $this->get('/admin/programs/'.A::id('members'));

        self::assertAdminPage($refused, 403);
        $refused->assertSee('data-code="secondFactorNeeded"', false)->assertDontSee('Upcoming classes');
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/sessions'), ...$this->api->callsTo('GET', $this->programPath('members'))], 'Neither the program nor its classes are read.');
    }

    public function test_a_refusal_of_retiring_is_shown_at_the_top_of_the_program_page(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('DELETE', $this->programPath('members'), 403, A::refusal('permissionMissing', 'You may not retire a program.', [], 'events.program.delete'));

        $sent = $this->from('/admin/programs/'.A::id('members'))->delete('/admin/programs/'.A::id('members'), ['etag' => self::PROGRAM_TAG]);

        $this->assertBackWithRefusal($sent, 'http://localhost/admin/programs/'.A::id('members'), 'You may not retire a program.');
    }

    public function test_delete_sends_the_tag_the_page_was_drawn_with_and_a_change_made_since_is_drawn_with_the_program_as_it_stands(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('DELETE', $this->programPath('members'), 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"', 'name' => 'Renamed since']));
        $page = '/admin/programs/'.A::id('members');

        $before = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'programHead');
        $this->from($page)->delete($page, ['etag' => self::PROGRAM_TAG])->assertRedirect('http://localhost'.$page);
        $after = (string) $this->get($page)->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e(self::PROGRAM_TAG).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame(self::PROGRAM_TAG, $this->api->callsTo('DELETE', $this->programPath('members'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, InPlace::part($after, 'programHead'), 'The box keeps the tag it was sent with until the program is opened again.');
        $this->assertStringContainsString('Renamed since', InPlace::part($after, 'programHead'), 'The page is drawn from the program as it stands.');
    }

    public function test_the_program_form_offers_the_declared_roster_types_and_a_new_program_starts_on_the_standard_roster_and_sends_it_only_when_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made', ['rosterType' => 'onboarding']));

        $html = (string) $this->get('/admin/programs/new', self::FROM_MODAL)->assertOk()->getContent();
        $choice = self::rosterChoice($html);

        $this->assertStringContainsString('<legend class="form-label">Roster</legend>', $choice);
        $this->assertMatchesRegularExpression('#name="rosterType" value="onboarding"[^>]*>\s*<span>Onboarding</span>#', $choice);
        $this->assertMatchesRegularExpression('#name="rosterType" value="standard" checked[^>]*>\s*<span>Standard roster</span>#', $choice);
        $this->assertStringContainsString('The page this program&#039;s instructors use for each class&#039;s people. Onboarding opens the onboarding tool with them.', $choice);
        $this->assertStringNotContainsString('disabled', $choice);

        foreach (['standard', 'onboarding'] as $chosen) {
            $this->post('/admin/programs', ['type' => 'class', 'name' => 'Safety class one', 'currency' => 'USD', 'rosterType' => $chosen, 'idempotencyKey' => str_repeat($chosen[0], 20)]);
        }
        $this->assertSame([['name' => 'Safety class one', 'type' => 'class'], ['name' => 'Safety class one', 'type' => 'class', 'rosterType' => 'onboarding']], array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body'));
    }

    public function test_the_edit_form_sends_the_roster_type_only_when_it_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 200, self::twoPrices('two'));

        $this->get('/admin/programs/'.A::id('two'))->assertOk()->assertSee('name="drawn[rosterType]" value="standard"', false);
        $drawn = [...self::edited([])['drawn'], 'rosterType' => 'standard'];
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited(['seats' => '10', 'rosterType' => 'standard']), 'drawn' => $drawn]);
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterType' => 'onboarding']), 'drawn' => $drawn]);

        $this->assertSame([['seats' => 10], ['rosterType' => 'onboarding']], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'));
    }

    public function test_the_roster_choice_is_drawn_disabled_with_its_words_for_an_admin_who_may_not_manage_programs(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();
        $choice = self::rosterChoice($html);

        $this->assertMatchesRegularExpression('#<fieldset class="mh-choices" disabled(="disabled")?>#', $choice);
        $this->assertStringContainsString(NoPermission::WORDS, $choice);
    }

    public function test_the_program_page_chooses_its_roster_type_and_keeps_a_type_not_installed_marked(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['rosterType' => 'onboarding']));
        $this->assertMatchesRegularExpression('#name="rosterType" value="onboarding" checked[^>]*>\s*<span>Onboarding</span>#', (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent());

        $this->api->forgetResponses();
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['rosterType' => 'woodshop', 'rosterTypeDeclared' => false]));
        $form = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#name="rosterType" value="woodshop" checked[^>]*>\s*<span>woodshop \(not installed\)</span>#', $form);
        $this->assertMatchesRegularExpression('#name="rosterType" value="standard"[^>]*>\s*<span>Standard roster</span>#', $form);
    }

    public function test_a_roster_type_the_server_refuses_is_drawn_beside_the_choice_in_its_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->fallback('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 422, A::refusal('unknownReference', 'That is not a roster type of this system.', ['rosterType' => 'It is not a roster type of this system.']));

        $this->from('/admin/programs/'.A::id('two'))->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterType' => 'woodshop']), 'drawn' => [...self::edited([])['drawn'], 'rosterType' => 'standard']]);
        $html = (string) $this->get('/admin/programs/'.A::id('two'))->assertOk()->getContent();
        $choice = self::rosterChoice($html);

        $this->assertStringContainsString('data-testid="rosterTypeRefused">It is not a roster type of this system.</div>', $choice);
    }

    public function test_a_new_program_starts_on_the_first_roster_scope_and_sends_the_scope_and_the_fields_added(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'members.privatePhoto.edit', 'members.dateOfBirth.edit', 'members.legalName.edit', 'members.person.edit', 'members.person.edit']);
        $this->api->fallback('GET', '/api/v1/profileFields', 200, A::list([self::profileField('skills', 'Skills')]));
        $this->api->respond('POST', '/api/v1/programs', 201, self::program('made'));

        $html = (string) $this->get('/admin/programs/new')->assertOk()->getContent();
        $scope = self::between($html, 'data-testid="programRosterScope"', 'data-testid="programEditableFields"');
        $this->assertMatchesRegularExpression('#name="rosterScope" value="registered" checked[^>]*>\s*<span>People registered for their classes</span>#', $scope);
        $this->assertMatchesRegularExpression('#name="rosterScope" value="notCompleted"[^>]*>\s*<span>Members who have not completed the program</span>#', $scope);
        $fields = self::line($html, 'programEditableFields');
        $this->assertStringContainsString('<legend class="form-label">Fields instructors can edit</legend>', $fields);
        $this->assertMatchesRegularExpression('#data-mh-pills-none\s*>None</p>#', $fields);
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/program-fields"', $fields);
        $this->assertStringContainsString('>+ Add a field</button>', $fields);
        $this->assertStringNotContainsString('disabled', $fields);

        $this->post('/admin/programs', ['type' => 'class', 'name' => 'Safety class one', 'currency' => 'USD', 'rosterScope' => 'notCompleted', 'editableFieldsSent' => '1', 'instructorEditableFields' => ['privatePhoto', 'profileField:skills'], 'idempotencyKey' => str_repeat('s', 20)]);
        $this->assertSame([['name' => 'Safety class one', 'type' => 'class', 'rosterScope' => 'notCompleted', 'instructorEditableFields' => [['field' => 'privatePhoto'], ['field' => 'profileField', 'profileFieldKey' => 'skills']]]], array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body'));
    }

    public function test_the_edit_form_draws_the_scope_and_the_pills_and_sends_each_only_where_it_changed(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'members.privatePhoto.edit', 'members.dateOfBirth.edit', 'members.legalName.edit', 'members.person.edit', 'members.person.edit']);
        $listed = self::twoPrices('two');
        $listed['instructorEditableFields'] = [['field' => 'privatePhoto'], ['field' => 'dateOfBirth']];
        $this->api->respond('GET', $this->programPath('two'), 200, $listed);
        $this->api->fallback('PATCH', $this->programPath('two'), 200, $listed);

        $html = (string) $this->get('/admin/programs/'.A::id('two'))->assertOk()->getContent();
        $this->assertStringContainsString('name="drawn[rosterScope]" value="registered"', $html);
        $this->assertStringContainsString('name="drawn[instructorEditableFields]" value="privatePhoto dateOfBirth"', $html);
        $fields = self::line($html, 'programEditableFields');
        $this->assertMatchesRegularExpression('#name="instructorEditableFields\[\]" value="privatePhoto".*data-mh-pill-name>Private photo</span>.*name="instructorEditableFields\[\]" value="dateOfBirth".*data-mh-pill-name>Date of birth</span>#s', $fields);
        $this->assertStringContainsString('aria-label="Remove Private photo"', $fields);
        $this->assertStringContainsString('aria-label="Remove Date of birth"', $fields);

        $drawn = [...self::edited([])['drawn'], 'rosterScope' => 'registered', 'instructorEditableFields' => 'privatePhoto dateOfBirth'];
        $kept = ['editableFieldsSent' => '1', 'instructorEditableFields' => ['privatePhoto', 'dateOfBirth']];
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterScope' => 'notCompleted']), ...$kept, 'drawn' => $drawn]);
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterScope' => 'registered']), ...$kept, 'instructorEditableFields' => ['dateOfBirth', 'emergencyContact'], 'drawn' => $drawn]);
        $this->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterScope' => 'registered', 'seats' => '10']), ...$kept, 'drawn' => $drawn]);

        $this->assertSame([
            ['rosterScope' => 'notCompleted'],
            ['instructorEditableFields' => [['field' => 'dateOfBirth'], ['field' => 'emergencyContact']]],
            ['seats' => 10],
        ], array_column($this->api->callsTo('PATCH', $this->programPath('two')), 'body'));
    }

    public function test_the_scope_and_the_pills_are_drawn_disabled_for_an_admin_who_may_not_manage_programs_and_send_nothing(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();
        $scope = self::between($html, 'data-testid="programRosterScope"', 'data-testid="programEditableFields"');
        $this->assertMatchesRegularExpression('#<fieldset class="mh-choices" disabled(="disabled")?>#', $scope);
        $this->assertStringContainsString(NoPermission::WORDS, $scope);
        $fields = self::line($html, 'programEditableFields');
        $this->assertMatchesRegularExpression('#data-testid="programEditableFieldsAdd"[^>]*disabled|disabled[^>]*data-testid="programEditableFieldsAdd"#', $fields);
        $this->assertMatchesRegularExpression('#name="editableFieldsSent" value="1" disabled#', $fields);
        $this->assertStringContainsString(NoPermission::WORDS, $fields);
    }

    public function test_the_fields_search_lists_only_those_the_admin_may_add_and_a_listed_field_they_may_not_set_draws_the_line_disabled(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'members.privatePhoto.edit']);
        $this->api->fallback('GET', '/api/v1/profileFields', 200, A::list([self::profileField('skills', 'Skills')]));

        $found = (string) $this->get('/admin/picks/program-fields')->assertOk()->getContent();
        $this->assertStringContainsString('data-id="privatePhoto" data-name="Private photo"', $found);
        foreach (['Date of birth', 'Emergency contact', 'Skills'] as $name) {
            $this->assertStringNotContainsString('data-name="'.$name.'"', $found, $name.' asks a permission the admin lacks.');
        }

        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['instructorEditableFields' => [['field' => 'dateOfBirth']]]));
        $fields = self::line((string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent(), 'programEditableFields');
        $this->assertStringContainsString('data-mh-pill-name>Date of birth</span>', $fields);
        $this->assertStringNotContainsString('data-mh-pill-remove', $fields);
        $this->assertMatchesRegularExpression('#name="editableFieldsSent" value="1" disabled#', $fields);
        $this->assertStringContainsString(NoPermission::WORDS, $fields);
    }

    public function test_a_refused_scope_and_a_refused_field_are_drawn_beside_them_in_the_servers_words(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, 'members.privatePhoto.edit']);
        $this->api->fallback('GET', $this->programPath('two'), 200, self::twoPrices('two'));
        $this->api->respond('PATCH', $this->programPath('two'), 422, A::refusal('programGrantsNothing', 'A program that grants no certification can\'t show its instructors members who have not completed it.', ['rosterScope' => 'The program grants no certification.']));
        $this->api->respond('PATCH', $this->programPath('two'), 403, A::refusal('permissionMissing', 'You do not have permission to let instructors edit that field.', ['instructorEditableFields.0' => 'Needs the permission that sets this field for everyone.'], permission: 'members.privatePhoto.edit'));
        $drawn = [...self::edited([])['drawn'], 'rosterScope' => 'registered', 'instructorEditableFields' => ''];

        $this->from('/admin/programs/'.A::id('two'))->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterScope' => 'notCompleted']), 'editableFieldsSent' => '1', 'drawn' => $drawn]);
        $html = (string) $this->get('/admin/programs/'.A::id('two'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="rosterScopeRefused">The program grants no certification.</div>', $html);
        $this->assertMatchesRegularExpression('#name="rosterScope" value="notCompleted" checked#', $html, 'The scope sent is drawn again.');

        $this->from('/admin/programs/'.A::id('two'))->patch('/admin/programs/'.A::id('two'), [...self::edited(['rosterScope' => 'registered']), 'editableFieldsSent' => '1', 'instructorEditableFields' => ['privatePhoto'],
            'mhPillShapes' => ['instructorEditableFields' => '{"":[["instructorEditableFields[]","{id}"]]}'], 'mhPillNames' => ['instructorEditableFields' => ['privatePhoto' => 'Private photo']], 'drawn' => $drawn]);
        $fields = self::line((string) $this->get('/admin/programs/'.A::id('two'))->assertOk()->getContent(), 'programEditableFields');
        $this->assertStringContainsString('id="program-instructorEditableFields-error">Needs the permission that sets this field for everyone.</div>', $fields);
        $this->assertStringContainsString('data-mh-pill-name>Private photo</span>', $fields, 'The field added is drawn again.');
    }

    public function test_the_program_page_chooses_its_roster_scope_and_lists_the_fields_its_instructors_can_edit_or_none(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->assertSee('name="rosterScope" value="registered" checked', false)->getContent();
        $this->assertMatchesRegularExpression('#data-mh-pills-none\s*>None</p>#', self::line($html, 'programEditableFields'));

        $this->api->forgetResponses();
        $this->api->fallback('GET', '/api/v1/profileFields', 200, A::list([self::profileField('skills', 'Skills')]));
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['rosterScope' => 'notCompleted', 'instructorEditableFields' => [['field' => 'dateOfBirth'], ['field' => 'profileField', 'profileFieldKey' => 'skills']]]));
        $this->get('/admin/programs/'.A::id('members'))->assertOk()
            ->assertSee('name="rosterScope" value="notCompleted" checked', false)
            ->assertSeeInOrder(['data-mh-pill-name>Date of birth</span>', 'data-mh-pill-name>Skills</span>'], false);
    }

    /**
     * One of the organization's own fields as listProfileFields answers it.
     *
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function profileField(string $key, string $name): array
    {
        return ['key' => $key, 'etag' => '"r4d7533d3649fbad0b8bd13d119433cab"', 'name' => $name, 'type' => 'text', 'choices' => null, 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * The sections a record's head links to, by their ids, in order.
     *
     * @param  string  $head  The head.
     * @return list<string>
     */
    private static function sectionLinks(string $head): array
    {
        preg_match_all('/data-mh-record-link="([^"]+)"/', $head, $links);

        return $links[1];
    }

    /**
     * The page from one mark to the next.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where it starts.
     * @param  string  $until  Where it ends.
     */
    private static function between(string $html, string $from, string $until): string
    {
        $start = strpos($html, $from);
        self::assertIsInt($start, 'The page draws '.$from.'.');
        $end = strpos($html, $until, $start);
        self::assertIsInt($end, 'The page draws '.$until.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }

    public function test_the_sessions_tab_lists_the_past_sessions_newest_first_with_their_counts_and_a_foot_row_of_totals(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());
        $avery = ['id' => A::id('avery'), 'etag' => '"r2449afa67b38b4094e765f4cd493f99b"', 'name' => 'Avery Example', 'photoUrl' => null];
        $blake = ['id' => A::id('blake'), 'etag' => '"rcb2d5b350ed29d60b0e111fb6a802c33"', 'name' => 'Blake Example', 'photoUrl' => null];
        $past = static fn (string $word, string $at, array $fields, string $state = 'published'): array => SessionsScreenTestCase::managed(['state' => $state], ['id' => A::id($word), 'etag' => '"r0a84af377aba34ee088a46b3953057cc"', 'startsAt' => $at, 'endsAt' => $at, 'over' => true, ...$fields]);
        $day = static fn (int $daysAgo): string => CarbonImmutable::now('UTC')->subDays($daysAgo)->setTime(18, 0)->format('Y-m-d\\TH:i:s\\Z');
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            $past('older', $day(40), ['etag' => '"r6b36bf7f0c505f3649ae6d4caa065a7c"', 'instructors' => [$avery], 'registeredCount' => 5, 'checkedInCount' => 4, 'completedCount' => 3]),
            $past('newer', $day(5), ['etag' => '"r888309b9332330b3ac45fb9b4e2ac827"', 'instructors' => [$avery, $blake], 'registeredCount' => 6, 'checkedInCount' => 5, 'completedCount' => 5]),
            $past('canceled', $day(20), ['registeredCount' => 9, 'checkedInCount' => 0, 'completedCount' => 0], 'canceled'),
            $past('today', $day(0), ['etag' => '"rcefa62b4faaeac0e509470487d4c854c"', 'over' => false, 'registeredCount' => 7, 'checkedInCount' => 0, 'completedCount' => 0]),
        ]));

        $html = self::squeezed((string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent());

        $query = $this->api->callsTo('GET', '/api/v1/sessions')[0]['query'];
        $this->assertSame(['until' => CarbonImmutable::now('UTC')->format('Y-m-d'), 'state' => 'published,private', 'programId' => A::id('members'), 'limit' => '200'], array_intersect_key($query, array_flip(['until', 'state', 'programId', 'limit'])), 'The program\'s published and private sessions up to today are read.');
        $card = substr($html, (int) strpos($html, 'data-testid="pastSessions"'));
        $card = substr($card, 0, (int) strpos($card, 'data-testid="instructors"'));
        $this->assertMatchesRegularExpression('#<th scope="col">Day</th><th scope="col">Instructors</th><th scope="col">Registered</th><th scope="col">Checked in</th><th scope="col">Completed</th>#', $card);
        $this->assertSame(2, substr_count($card, '<tr data-testid="pastSession">'), 'A session not over and a canceled one are left out.');
        $row = static fn (string $word, int $daysAgo, string $instructors, string $counts): string => '<tr data-testid="pastSession"><td data-label="Day"><a href="http://localhost/admin/sessions/'.A::id($word).'"><time datetime="'.$day($daysAgo).'">[^<]+</time></a></td>'
            .'<td data-label="Instructors">'.$instructors.'</td>'.$counts.'</tr>';
        $this->assertMatchesRegularExpression('#'.$row('newer', 5, 'Avery Example, Blake Example', '<td data-label="Registered">6</td><td data-label="Checked in">5</td><td data-label="Completed">5</td>')
            .$row('older', 40, 'Avery Example', '<td data-label="Registered">5</td><td data-label="Checked in">4</td><td data-label="Completed">3</td>').'#', $card, 'Newest first, each day a link to the session, with its instructors and its three counts.');
        $this->assertMatchesRegularExpression('#<tr data-testid="pastSessionsTotals"><th scope="row" colspan="2" data-label="Day">All 2 past sessions</th><td data-label="Registered">11</td><td data-label="Checked in">9</td><td data-label="Completed">8</td></tr>#', $card, 'The foot row totals the rows.');
    }

    public function test_past_more_sessions_than_are_shown_are_read_back_from_today_and_the_foot_says_the_latest_of_how_many_with_a_dash_for_a_count_not_given(): void
    {
        $this->signInHolding([self::VIEW]);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members'));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, self::instructors());
        $day = static fn (int $daysAgo): string => CarbonImmutable::now('UTC')->subDays($daysAgo)->setTime(18, 0)->format('Y-m-d\\TH:i:s\\Z');
        $past = static fn (string $word, int $daysAgo): array => SessionsScreenTestCase::managed(['state' => 'published'], ['id' => A::id($word), 'etag' => '"r0a84af377aba34ee088a46b3953057cc"', 'startsAt' => $day($daysAgo), 'endsAt' => $day($daysAgo), 'over' => true]);
        $this->api->respond('GET', '/api/v1/sessions', 200, [...A::list([$past('oldest', 200)], 'next'), 'totalSize' => ProgramSessionsCard::MOST + 500, 'totalSizeIsMore' => false]);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$past('older', 40), $past('newer', 5)]));

        $html = self::squeezed((string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent());

        $reads = $this->api->callsTo('GET', '/api/v1/sessions');
        $this->assertSame('true', $reads[0]['query']['returnTotalSize'] ?? null, 'The first page is read with its count.');
        $this->assertSame([CarbonImmutable::now('UTC')->subDays(364)->format('Y-m-d'), CarbonImmutable::now('UTC')->format('Y-m-d')], [$reads[1]['query']['from'] ?? null, $reads[1]['query']['until'] ?? null], 'Past the most shown, the newest are read back from today a span at a time.');
        $card = substr($html, (int) strpos($html, 'data-testid="pastSessions"'));
        $card = substr($card, 0, (int) strpos($card, 'data-testid="instructors"'));
        $this->assertMatchesRegularExpression('#'.A::id('newer').'.*'.A::id('older').'#', $card, 'Newest first.');
        $this->assertStringContainsString('data-label="Day">The latest 2 of 1,500 past sessions</th><td data-label="Registered">—</td><td data-label="Checked in">—</td><td data-label="Completed">—</td>', $card, 'The latest of how many, and a dash where a count was not given.');
    }

    public function test_an_event_programs_class_controls_are_drawn_disabled_with_the_words_of_not_a_class_and_never_left_out(): void
    {
        $this->signInHolding([self::VIEW, ...self::MANAGE, self::MARK, 'money.payArrangement.edit', 'certifications.certification.view', 'certifications.certification.edit']);
        $this->api->respond('GET', $this->programPath('members'), 200, self::program('members', ['type' => 'event', 'name' => 'Open evening']));
        $this->api->respond('GET', $this->programPath('members').'/instructors', 200, A::list([]));

        $html = (string) $this->get('/admin/programs/'.A::id('members'))->assertOk()->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $words = ProgramWords::NOT_A_CLASS;

        $this->assertSame('This program is an event, so it has no instructors, pay arrangement, certifications or reviews.', $words, 'The words are the refusal notAClass\'s.');
        $this->assertSame('Event', trim((string) $document->querySelector('[data-testid="programType"] p')?->textContent), 'Details holds the type, read only.');
        foreach (['classOnlyCertifications' => 'certifications', 'classOnlyRoster' => 'roster', 'programReviews' => 'reviews', 'payNotAClass' => 'Instructor pay'] as $testid => $what) {
            $group = $document->querySelector('fieldset[data-testid="'.$testid.'"]');
            $this->assertNotNull($group, 'The '.$what.' are drawn.');
            $this->assertTrue($group->hasAttribute('disabled'), 'The '.$what.' are drawn disabled.');
            $this->assertStringContainsString($words, (string) $group->textContent, 'The '.$what.' say why.');
        }
        foreach (['programRequires', 'programGrants', 'programRefreshes', 'programRosterType', 'programSessionReviewsAsked'] as $testid) {
            $this->assertNotNull($document->querySelector('[data-testid="'.$testid.'"]'), $testid.' is drawn, not left out.');
        }
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote($words, '/').'" data-testid="addInstructor">/', $html, 'Add an instructor is drawn disabled with the words.');
        $this->assertStringNotContainsString('href="http://localhost/admin/programs/'.A::id('members').'/instructors/find"', $html);
    }

    /**
     * A page's HTML with the white space between its tags and their text taken out.
     *
     * @param  string  $html  The page.
     */
    private static function squeezed(string $html): string
    {
        return (string) preg_replace(['/>\s+/', '/\s+</'], ['>', '<'], $html);
    }
}
