<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\Programs\RosterScope;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\People\PersonListing;
use App\Services\People\PersonProgramFilters;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonFilter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Programs\StudentsTestCase;

/**
 * What the list of people costs kept to a coming registration beside a program (docs/design.md ADM-1,
 * API-5, REP-3): a page of the list, a person's place in it and a run of the people's report each read
 * the same number of statements for one person as for thirty, since the filter is one condition of the
 * list's own query and the program's rule is read once for a page or a batch.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PeopleRegistrationFilterStatementsTest extends StudentsTestCase
{
    public function test_a_page_its_neighbors_and_a_report_run_cost_the_same_for_one_registrant_and_for_thirty(): void
    {
        $this->freezeTime();
        $listing = $this->app->make(PersonListing::class);
        $programs = $this->app->make(PersonProgramFilters::class);
        [, $as] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [$fewProgram, $fewPerson] = $this->programWith(1);
        [$manyProgram, $manyPerson] = $this->programWith(30);
        $filter = static fn (Program $program): PersonFilter => $programs->forPrograms(new PersonFilter(hasComingRegistration: true), [PersonProgramFilters::REGISTERED_FOR => $program]);
        $run = fn (Program $program): int => $this->statementsOf(function () use ($program, $as): void {
            $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => ['hasComingRegistration' => 'true', 'registeredForProgramId' => $program->public_id]], $as)->assertStatus(202)->assertJsonPath('state', 'done');
        });

        $page = $listing->page($filter($manyProgram), new PageRequest(limit: 100));
        $this->assertInstanceOf(Page::class, $page);
        $this->assertCount(30, $page->items, 'The page holds the thirty.');
        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $listing->page($filter($fewProgram), new PageRequest(limit: 100))),
            $this->statementsOf(static fn (): mixed => $listing->page($filter($manyProgram), new PageRequest(limit: 100))),
            'A page costs the same.',
        );
        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $listing->neighbors($filter($fewProgram), $fewPerson)),
            $this->statementsOf(static fn (): mixed => $listing->neighbors($filter($manyProgram), $manyPerson)),
            'A person\'s neighbors cost the same.',
        );
        $run($fewProgram);
        $this->assertSame($run($fewProgram), $run($manyProgram), 'A run of the report costs the same.');
    }

    /**
     * A program with as many people registered for its coming sessiones.
     *
     * @param  int  $count  How many.
     * @return array{0: Program, 1: Person} The program, and one of its registrants.
     */
    private function programWith(int $count): array
    {
        [$session, $program] = $this->scopedClass(RosterScope::Registered);
        $sessions = [$session];
        // A class seats ten.
        while (count($sessions) * 10 < $count) {
            $sessions[] = $this->aClass(programId: $program->public_id);
        }
        $registrant = 0;
        for ($index = 0; $index < $count; $index++) {
            $registrant = $this->registered($sessions[intdiv($index, 10)], $this->member(null))->person_id;
        }

        return [$program, $this->stored(Person::class)->whereKey($registrant)->sole()];
    }

    /**
     * How many statements something ran.
     *
     * @param  \Closure(): mixed  $work  What runs.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        // The listener stays for the test, and what it counts later is not returned.
        return $count;
    }
}
