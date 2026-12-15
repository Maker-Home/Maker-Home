<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboarding;
use App\Http\Middleware\RespondToModal;
use App\Support\Api\OperationPermission;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OnboardingPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ProgramAnswers;

/**
 * The first page of onboarding for an instructor, who does not list every person (docs/design.md MEM-22,
 * EVT-1, POR-12): drawn by the programs they teach whose roster type is Onboarding and whose roster scope
 * shows members who have not completed them, each with its Waiting and its search; a scan, which opens
 * the person by the one such program or links each; and Orientation in the home's Utilities card (POR-22),
 * open to a person who holds any of the permissions the steps act with.
 */
final class OnboardingByProgramTest extends PortalTestCase
{
    /** The first page. */
    private const string PAGE = '/portal/onboarding';

    /** The API's list of people. */
    private const string PEOPLE = '/api/v1/people';

    /** A badge's code, as a scan reads it. */
    private const string CODE = 'MHB1.Tq8Lr2TzKc6Nv4Yb9Jd3Hs5Fx7Gm1Pa0Ue.k3Vt9Rz2Qw6Ly8Nc4Bd1Hf5Xs7Jm0Gp';

    /** What a guide holds by their instructor certification: the steps' permissions, within its program. */
    private const array GUIDE = ['members.identityCheck.create', 'members.programField.edit', 'certifications.certificationHolding.create'];

    /**
     * An Onboarding program that shows its instructors members who have not completed it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields in place of those.
     * @return array<string, mixed>
     */
    private static function onboardingProgram(string $word, string $name, array $fields = []): array
    {
        return ProgramAnswers::program($word, ['name' => $name, 'rosterType' => 'onboarding', 'rosterScope' => 'notCompleted', ...$fields]);
    }

    /**
     * A student as the list of people answers an instructor: the id, the display name and whether they gave a photo.
     *
     * @param  string  $word  The word their id is made from.
     * @param  string  $displayName  Their display name.
     * @return array<string, mixed>
     */
    private static function student(string $word, string $displayName): array
    {
        return ['id' => A::id($word), 'etag' => '"rc8525bdf574a61a34fb2554cc8ca473d"', 'displayName' => $displayName, 'photoUrl' => null];
    }

    public function test_an_instructor_finds_waiting_the_members_of_their_program_who_have_not_completed_it_each_opening_with_the_program(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::onboardingProgram('orientation', 'New member orientation'), ProgramAnswers::program('lathe', ['rosterType' => 'onboarding']), ProgramAnswers::program('saw', ['rosterScope' => 'notCompleted'])]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([self::student('newMember', 'Sam')]));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(['instructorId' => $this->personId, 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/programs')[0]['query']);
        $calls = $this->api->callsTo('GET', self::PEOPLE);
        $this->assertCount(1, $calls, 'Only the program that is Onboarding and shows members who have not completed it is read.');
        $this->assertSame(['sort' => '-createdAt', 'notCompletedProgramId' => A::id('orientation'), 'limit' => '25'], $calls[0]['query']);
        $waiting = InPlace::part((string) $page->getContent(), ShowOnboarding::WAITING);
        $this->assertStringContainsString('<h2 class="card-title" id="waitingTitle-'.A::id('orientation').'">Waiting</h2>', $waiting);
        $this->assertMatchesRegularExpression('#data-testid="personName">Sam</span>\s*</span>\s*<a class="btn btn-outline-primary" href="http://localhost/portal/onboarding/'.A::id('newMember').'\?program='.A::id('orientation').'" data-testid="personOpen">#', $waiting, 'A student\'s row draws no day joined, and opens with the program.');
    }

    public function test_an_instructor_who_may_not_identify_a_person_by_a_code_is_drawn_scan_a_code_disabled_and_search_enabled(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::onboardingProgram('orientation', 'New member orientation')]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button type="button"[^>]*\sdisabled[^>]*data-testid="scanPanelButton"#', $html);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary mh-combobox__send" data-mh-combobox-send data-testid="onboardingNameSend">Search</button>#', $html);
    }

    public function test_an_instructors_search_is_by_name_among_their_students_who_have_not_completed_each_program(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::onboardingProgram('orientation', 'New member orientation')]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([self::student('newMember', 'Sam')]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([]));

        $page = $this->get(self::PAGE.'?search=Sam')->assertOk();

        $this->assertSame(['search' => 'Sam', 'notCompletedProgramId' => A::id('orientation'), 'limit' => '10'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $results = InPlace::part((string) $page->getContent(), ShowOnboarding::RESULTS);
        $this->assertStringContainsString('>Results</h2>', $results);
        $this->assertStringContainsString('href="http://localhost/portal/onboarding/'.A::id('newMember').'?program='.A::id('orientation').'"', $results);
    }

    public function test_two_such_programs_are_two_waiting_cards_titled_by_the_program_and_each_person_found_names_its_program(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::onboardingProgram('orientation', 'New member orientation'), self::onboardingProgram('woodshop', 'Woodshop orientation')]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([self::student('newMember', 'Sam')]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([self::student('other', 'Riley')]));
        $this->api->respond('GET', self::PEOPLE, 200, A::list([]));

        $html = (string) $this->get(self::PAGE.'?search=Sam')->assertOk()->getContent();

        $this->assertSame([A::id('orientation'), A::id('orientation'), A::id('woodshop'), A::id('woodshop')], array_map(static fn (array $call): string => $call['query']['notCompletedProgramId'], $this->api->callsTo('GET', self::PEOPLE)));
        $this->assertMatchesRegularExpression('#data-name="Sam" data-detail="New member orientation".*data-name="Riley" data-detail="Woodshop orientation"#s', InPlace::part($html, ShowOnboarding::RESULTS));
        $this->assertMatchesRegularExpression('#>New member orientation · Waiting</h2>.*>Woodshop orientation · Waiting</h2>#s', InPlace::part($html, ShowOnboarding::WAITING));
    }

    public function test_a_scan_by_an_instructor_of_one_such_program_opens_the_person_with_the_program(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('POST', '/api/v1/people/identify', 200, self::student('newMember', 'Sam'));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::onboardingProgram('orientation', 'New member orientation'), ProgramAnswers::program('lathe', ['rosterType' => 'onboarding'])]));

        $this->call('POST', self::PAGE.'/scan', ['credential' => self::CODE], [], [], InPlace::pressed(ShowOnboarding::SCAN, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/onboarding/'.A::id('newMember').'?program='.A::id('orientation'));

        $this->assertSame(['instructorId' => $this->personId, 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/programs')[0]['query']);
    }

    public function test_a_scan_by_an_instructor_of_two_such_programs_opens_the_person_with_a_link_for_each(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('POST', '/api/v1/people/identify', 200, self::student('newMember', 'Sam'));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::onboardingProgram('orientation', 'New member orientation'), self::onboardingProgram('woodshop', 'Woodshop orientation')]));
        $person = 'http://localhost/portal/onboarding/'.A::id('newMember');

        $this->call('POST', self::PAGE.'/scan', ['credential' => self::CODE], [], [], InPlace::pressed(ShowOnboarding::SCAN, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $person);
        $this->api->respond('GET', '/api/v1/people/'.A::id('newMember'), 200, self::personResponse(A::id('newMember'), ['displayName' => 'Sam', 'privatePhoto' => null, 'status' => 'good']));
        $html = (string) $this->get($person)->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/programs'), 'The programs are read once, by the scan.');
        $this->assertStringContainsString('<a class="btn mh-btn--soft w-100" href="'.$person.'?program='.A::id('orientation').'" data-testid="onboardingOpenForProgram">Open for New member orientation</a>', $html);
        $this->assertStringContainsString('<a class="btn mh-btn--soft w-100" href="'.$person.'?program='.A::id('woodshop').'" data-testid="onboardingOpenForProgram">Open for Woodshop orientation</a>', $html);
    }

    public function test_an_instructor_who_teaches_no_such_program_is_told_so_and_nobody_is_read(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([ProgramAnswers::program('lathe')]));

        $page = $this->get(self::PAGE.'?search=Sam')->assertOk();

        $page->assertSee('data-testid="onboardingNoProgram">'.ShowOnboarding::NO_PROGRAM.'</p>', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE));
    }

    /**
     * The permission each step's call asks.
     *
     * @return array<string, array{string}>
     */
    public static function stepPermissions(): array
    {
        $permissions = array_map(OperationPermission::of(...), OnboardingPermissions::STEPS);

        return array_combine($permissions, array_map(static fn (string $permission): array => [$permission], $permissions));
    }

    #[DataProvider('stepPermissions')]
    public function test_orientation_is_open_to_a_holder_of_any_one_of_the_steps_permissions(string $permission): void
    {
        $this->signInAsMember(permissions: [$permission]);

        $this->get('/portal')->assertOk()->assertSee('href="http://localhost/portal/onboarding" data-testid="utilitiesOrientation"', false);
    }

    public function test_the_page_is_disabled_for_a_person_who_holds_none_of_them(): void
    {
        $this->signInAsMember(permissions: ['members.person.view', 'members.personPhoto.view']);
        $page = $this->get(self::PAGE);

        $page->assertSee('data-testid="onboardingNoPermission">'.NoPermission::WORDS.'</p>', false);
    }
}
