<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Contracts\Certifications\CertificationRepository;
use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Audit\MigrationWindow;
use App\Services\Programs\ProgramActiveInstructorsTable;
use App\Services\Programs\ProgramInstructors;
use App\Support\Programs\ProgramSettings;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A program that needs more instructors, and the caller as an instructor of a program (docs/design.md
 * EVT-41, CERT-11, API-5, SEC-10): a program not retired needs more while the people active for it number
 * the setting or fewer, and every reader is given it; a page of programs reads it, and the caller as an
 * instructor of each, in the same statements however many they teach. The list keeps the programs that need more, or
 * those that do not, and the programs a person is on the list of instructors of: the caller's own person
 * from anyone, another person only from a caller who sees the instructors of every program, and from anyone
 * else that is refused as a missing permission is and counted so, before anything is read. While the
 * migration that adds who is active is pending, everyone on a list counts as active.
 */
final class ProgramInstructorNeedsTest extends ProgramsTestCase
{
    public function test_a_program_needs_more_instructors_under_the_setting_and_at_it_and_not_over_it_for_every_reader(): void
    {
        $none = $this->programs->withTwoPrices();
        $one = $this->programs->withTwoPrices();
        $two = $this->programs->withTwoPrices();
        $this->instructor($one);
        $this->instructor($two);
        $this->instructor($two);
        [, $reader] = $this->signedIn();

        $this->assertSame([true, true, false], [$this->needs($none, $reader), $this->needs($one, $reader), $this->needs($two, $reader)]);
    }

    public function test_the_setting_at_zero_and_changed_moves_where_a_program_needs_more(): void
    {
        $none = $this->programs->withTwoPrices();
        $one = $this->programs->withTwoPrices();
        $two = $this->programs->withTwoPrices();
        $this->instructor($one);
        $this->instructor($two);
        $this->instructor($two);
        [, $reader] = $this->signedIn();

        $this->settings->set(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 0);
        $this->assertSame([true, false, false], [$this->needs($none, $reader), $this->needs($one, $reader), $this->needs($two, $reader)]);
        $this->settings->set(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 2);
        $this->assertSame([true, true, true], [$this->needs($none, $reader), $this->needs($one, $reader), $this->needs($two, $reader)]);
    }

    public function test_a_retired_program_never_needs_more(): void
    {
        $program = $this->programs->withTwoPrices();
        [, $admin] = $this->programAdmin();
        $this->assertTrue($this->needs($program, $admin));

        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$program->public_id, headers: $admin)->assertStatus(200);

        $this->assertFalse($this->needs($program, $admin));
    }

    public function test_an_instructor_marked_not_active_or_taken_off_leaves_the_program_needing_more(): void
    {
        $resting = $this->programs->withTwoPrices();
        $restingOne = $this->instructor($resting);
        $this->instructor($resting);
        $left = $this->programs->withTwoPrices();
        $leaving = $this->instructor($left);
        $this->instructor($left);
        [, $admin] = $this->programAdmin();
        $this->assertSame([false, false], [$this->needs($resting, $admin), $this->needs($left, $admin)]);

        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($resting, $restingOne, false));
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$left->public_id.'/instructors/'.$leaving->public_id, headers: $admin)->assertStatus(204);

        $this->assertSame([true, true], [$this->needs($resting, $admin), $this->needs($left, $admin)]);
    }

    public function test_the_filter_keeps_the_programs_that_need_more_or_those_that_do_not_and_the_pages_stay_whole(): void
    {
        $none = $this->programs->withTwoPrices();
        $two = $this->programs->withTwoPrices();
        $this->instructor($two);
        $this->instructor($two);
        $alsoNone = $this->programs->withTwoPrices();
        [, $reader] = $this->signedIn();
        $mine = [$none->public_id, $two->public_id, $alsoNone->public_id];
        // The three share a word of their own, and the pages are searched by it, so they hold this test's
        // programs alone whatever programs other tests of the run left.
        $word = $this->unknownId()->value;
        [, $admin] = $this->programAdmin();
        foreach ($mine as $index => $program) {
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['name' => sprintf('Program %02d %s', $index, $word)], $admin)->assertStatus(200);
        }

        $this->assertSame([$none->public_id, $alsoNone->public_id], $this->idsAmong($mine, 'search='.$word.'&needsMoreInstructors=true', $reader));
        $this->assertSame([$two->public_id], $this->idsAmong($mine, 'search='.$word.'&needsMoreInstructors=false', $reader));
        $this->assertSame($mine, $this->idsAmong($mine, 'search='.$word, $reader));
        $this->callOperation('GET', '/api/v1/programs?needsMoreInstructors=maybe', headers: $reader)->assertStatus(400);
    }

    public function test_yours_says_whether_the_caller_is_on_the_list_and_active_retired_programs_included(): void
    {
        $program = $this->programs->withTwoPrices();
        $retired = $this->programs->withTwoPrices();
        $teacher = $this->instructor($program);
        [$admin, $adminAs] = $this->programAdmin();
        $this->instructor($retired, $admin);
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$retired->public_id, headers: $adminAs)->assertStatus(200);
        $as = $this->callers->signedIn($teacher)['headers'];
        $stranger = $this->callers->signedIn($this->people->withSignIn())['headers'];

        $this->assertSame(['active' => true], ApiTestCase::withoutTags($this->read($program, $as)['yours']['instructor']));
        $this->assertSame(['active' => true], ApiTestCase::withoutTags($this->read($retired, $adminAs)['yours']['instructor']), 'A retired program read by its id.');
        $this->assertNull($this->read($program, $stranger)['yours']['instructor']);
        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($program, $teacher, false));
        $this->assertSame(['active' => false], ApiTestCase::withoutTags($this->read($program, $as)['yours']['instructor']));
    }

    public function test_a_page_reads_whether_each_needs_more_and_the_caller_as_an_instructor_in_the_same_statements_however_many_they_teach(): void
    {
        // The programs an earlier test of the run left are read too, so the programs taught are taken from the page
        // itself, of class programs alone, since only a class has instructors.
        $this->freezeTime();
        for ($made = 0; $made < 4; $made++) {
            $this->programs->withTwoPrices();
        }
        $onPage = (array) $this->callOperation('GET', '/api/v1/programs?limit=20&type=class', headers: $this->callers->signedIn($this->people->withSignIn())['headers'])->assertStatus(200)->json('items');
        $programs = array_map(fn (mixed $item): Program => $this->stored(Program::class)->where('public_id', is_array($item) ? $item['id'] ?? null : null)->sole(), array_slice($onPage, 0, 4));
        $this->assertCount(4, $programs);
        $one = $this->instructor($programs[0]);
        $all = $this->instructor($programs[0]);
        foreach (array_slice($programs, 1) as $program) {
            $this->instructor($program, $all);
        }
        $read = fn (Person $person): array => $this->statementsOfAPage($this->callers->signedIn($person)['headers']);

        [$oneTotal, $oneNeeds, $oneYours] = $read($one);
        [$allTotal, $allNeeds, $allYours] = $read($all);

        $this->assertSame($oneNeeds, $allNeeds, 'Whether each needs more, in the same statements for the page.');
        $this->assertSame($oneYours, $allYours, 'The programs the caller is on the list of, in the same statements.');
        $this->assertSame($oneTotal, $allTotal, 'One program taught costs what four do.');
    }

    public function test_the_setting_is_never_under_zero(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 0));
        $this->assertNull($checks->problem(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 1));
        $this->assertSame('This setting is a whole number of at least 0.', $checks->problem(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, -1));
    }

    public function test_while_the_migration_is_pending_everyone_on_a_list_counts_as_active(): void
    {
        $program = $this->programs->withTwoPrices();
        $resting = $this->instructor($program);
        $this->instructor($program);
        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($program, $resting, false));
        $as = $this->callers->signedIn($resting)['headers'];
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE program_active_instructors');
            });
            $this->tableAsked();

            $answer = $this->read($program, $as);
            $this->assertFalse($answer['needsMoreInstructors']);
            $this->assertSame(['active' => true], ApiTestCase::withoutTags($answer['yours']['instructor']));
            $this->assertSame([$program->public_id], $this->idsAmong([$program->public_id], 'needsMoreInstructors=false', $as));
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    public function test_one_s_own_id_is_taken_from_a_member_an_instructor_and_an_admin(): void
    {
        $program = $this->programs->withTwoPrices();
        $other = $this->programs->withTwoPrices();
        $teacher = $this->instructor($program);
        [$member, $memberAs] = $this->signedIn();
        [$admin, $adminAs] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $this->instructor($other, $admin);
        $mine = [$program->public_id, $other->public_id];

        $this->assertSame([$program->public_id], $this->idsAmong($mine, 'instructorId='.$teacher->public_id, $this->callers->signedIn($teacher)['headers']));
        $this->assertSame([], $this->idsAmong($mine, 'instructorId='.$member->public_id, $memberAs));
        $this->assertSame([$other->public_id], $this->idsAmong($mine, 'instructorId='.$admin->public_id, $adminAs));
    }

    public function test_another_s_id_is_taken_with_the_permission_and_an_id_that_names_nobody_lists_nothing(): void
    {
        $program = $this->programs->withTwoPrices();
        $teacher = $this->instructor($program);
        [, $admin] = $this->signedIn([Permission::EventsProgramInstructorView]);

        $this->assertSame([$program->public_id], $this->idsAmong([$program->public_id], 'instructorId='.$teacher->public_id, $admin));
        $this->callOperation('GET', '/api/v1/programs?instructorId='.$this->unknownId()->value, headers: $admin)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
    }

    public function test_another_s_id_without_the_permission_is_refused_and_counted_the_same_whether_or_not_they_teach(): void
    {
        $program = $this->programs->withTwoPrices();
        $teacher = $this->instructor($program);
        $teachesNothing = $this->people->withSignIn();
        $colleague = $this->instructor($program);
        [, $member] = $this->signedIn();

        $errors = [];
        foreach (['a member' => $member, 'another instructor' => $this->callers->signedIn($colleague)['headers']] as $who => $as) {
            foreach ([$teacher, $teachesNothing] as $named) {
                $before = $this->refusalsCounted();
                $refused = $this->callOperation('GET', '/api/v1/programs?instructorId='.$named->public_id, headers: $as)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsProgramInstructorView->value);
                $this->assertRespondsAsDeclared($refused);
                $this->assertSame($before + 1, $this->refusalsCounted(), $who);
                $errors[] = $refused->json('error');
            }
        }
        $this->assertSame([$errors[0]], array_values(array_unique($errors, SORT_REGULAR)), 'The same refusal whoever is named.');
    }

    public function test_another_s_id_is_refused_while_the_powers_are_not_live(): void
    {
        $program = $this->programs->withTwoPrices();
        $teacher = $this->instructor($program);
        [$admin] = $this->signedIn([Permission::EventsProgramInstructorView]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        $before = $this->refusalsCounted();

        $this->callOperation('GET', '/api/v1/programs?instructorId='.$teacher->public_id, headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $this->assertSame($before + 1, $this->refusalsCounted());
    }

    public function test_a_key_has_no_person_of_its_own_and_is_taken_only_with_the_permission(): void
    {
        $program = $this->programs->withTwoPrices();
        $teacher = $this->instructor($program);
        $without = $this->key([Permission::EventsProgramView]);
        $with = $this->key([Permission::EventsProgramView, Permission::EventsProgramInstructorView]);

        $this->callOperation('GET', '/api/v1/programs?instructorId='.$teacher->public_id, headers: $without)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsProgramInstructorView->value);
        $this->assertSame([$program->public_id], $this->idsAmong([$program->public_id], 'instructorId='.$teacher->public_id, $with));
    }

    /**
     * Whether a program needs more instructors, as a caller reads it by its id.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  Who calls.
     */
    private function needs(Program $program, array $as): bool
    {
        $needs = $this->read($program, $as)['needsMoreInstructors'];
        $this->assertIsBool($needs);

        return $needs;
    }

    /**
     * A program as a caller reads it by its id.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  Who calls.
     * @return array<string, mixed>
     */
    private function read(Program $program, array $as): array
    {
        /** @var array<string, mixed> */
        return (array) $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as)->assertStatus(200)->json();
    }

    /**
     * How many statements one read of a page of programs makes, after the same read once before: in all,
     * those that ask whether each needs more instructors, and those that ask which the caller is on the
     * list of instructors of.
     *
     * @param  array<string, string>  $as  Who calls.
     * @return array{0: int, 1: int, 2: int}
     */
    private function statementsOfAPage(array $as): array
    {
        $path = '/api/v1/programs?limit=20&type=class';
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $naming = static fn (string $text): int => count(array_filter($log, static fn (array $query): bool => str_contains((string) $query['query'], $text)));

        return [count($log), $naming('needs_more_instructors'), $naming('AS active')];
    }

    /**
     * The ids among some that the list gives with a filter, in the list's order, every page read two at a
     * time.
     *
     * @param  list<string>  $among  The program ids looked for.
     * @param  string  $filter  The filter of the query; empty for none.
     * @param  array<string, string>  $as  Who calls.
     * @return list<string>
     */
    private function idsAmong(array $among, string $filter, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/programs?limit=2'.($filter === '' ? '' : '&'.$filter).($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $page = (array) $response->json('items');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
            if ($cursor !== null) {
                $this->assertCount(2, $page, 'A page before the last is full.');
            }
            foreach ($page as $item) {
                $id = is_array($item) ? (string) ($item['id'] ?? '') : '';
                if (in_array($id, $among, true)) {
                    $ids[] = $id;
                }
            }
        } while ($cursor !== null);
        $order = array_flip($among);
        usort($ids, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return $ids;
    }

    /**
     * A person added to a program's instructors through the service, active at once.
     *
     * @param  Program  $program  The program.
     * @param  ?Person  $person  Who; a new person with a sign-in when null.
     */
    private function instructor(Program $program, ?Person $person = null): Person
    {
        $person ??= $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
        $program->refresh();

        return $person;
    }

    /**
     * An admin who manages and reads every program and sees who teaches them and their names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function programAdmin(): array
    {
        return $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }

    /**
     * A key that calls alone, given some permissions, and the header that names it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string>
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * Ask anew whether the table is there: a new guard, and the shared services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->swap(ProgramActiveInstructorsTable::class, new ProgramActiveInstructorsTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([NewlyCertified::class, CertificationRepository::class, ProgramInstructorList::class] as $shared) {
            $this->app->forgetInstance($shared);
        }
    }
}
