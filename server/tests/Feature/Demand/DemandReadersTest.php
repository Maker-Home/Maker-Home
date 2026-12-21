<?php

declare(strict_types=1);

namespace Tests\Feature\Demand;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramInstructors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who reads the demand for a program (docs/design.md EVT-20, PRM-15, SEC-2): an admin who holds the
 * permission for every program reads it on every program, by the list and by the id; a person on a program's
 * list of instructors reads it on that program and no other, and only with a second factor live; a member
 * who reads the program, and a key without the permission, are given none. The three filters on demand are
 * taken only from a caller who holds the permission for every program, and refused to anyone else as a
 * missing permission is, and counted so; they are in the query, so the pages stay whole. A page of
 * programs costs the same statements whether its caller teaches one of them or ten. A person taken off a
 * program's list reads no demand of it from their next request.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class DemandReadersTest extends DemandTestCase
{
    public function test_an_admin_reads_every_program_s_demand_and_a_teacher_only_their_own_s(): void
    {
        $taught = $this->demandProgram();
        $other = $this->demandProgram();
        [, $teacher] = $this->teacherOf($taught);
        [, $otherTeacher] = $this->teacherOf($other);
        [, $member] = $this->signedIn(person: $this->member());
        $admin = $this->demandAdmin();

        foreach ([$taught, $other] as $program) {
            $this->assertArrayHasKey('demand', $this->read($program, $admin));
            $this->assertArrayHasKey('demand', $this->listed($program, $admin));
        }
        $this->assertArrayHasKey('demand', $this->read($taught, $teacher));
        $this->assertArrayHasKey('demand', $this->listed($taught, $teacher));
        foreach ([[$other, $teacher], [$taught, $otherTeacher], [$taught, $member], [$taught, $this->key([Permission::EventsProgramView])]] as [$program, $as]) {
            $this->assertArrayNotHasKey('demand', $this->read($program, $as));
            $this->assertArrayNotHasKey('demand', $this->listed($program, $as));
        }
        $this->assertArrayHasKey('demand', $this->read($taught, $this->key([Permission::EventsProgramView, Permission::EventsDemandView])));
        // A teacher is given nothing an admin of the program is given beside the demand.
        $read = $this->read($taught, $teacher);
        $this->assertArrayNotHasKey('access', $read);
        $this->assertArrayNotHasKey('instructorCertification', $read);
        $this->assertArrayHasKey('access', $this->read($taught, $admin));
    }

    public function test_a_teacher_taken_off_the_list_reads_no_demand_on_their_next_request(): void
    {
        $program = $this->demandProgram();
        [$person, $teacher] = $this->teacherOf($program);
        $this->assertArrayHasKey('demand', $this->read($program, $teacher));
        $this->assertArrayHasKey('demand', $this->listed($program, $teacher));
        [, $programAdmin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->callOperation('DELETE', '/api/v1/programs/'.$program->public_id.'/instructors/'.$person->public_id, headers: $programAdmin)->assertStatus(204);

        $this->assertArrayNotHasKey('demand', $this->read($program, $teacher));
        $this->assertArrayNotHasKey('demand', $this->listed($program, $teacher));
    }

    #[Group('slow')]
    public function test_a_page_of_programs_costs_the_same_statements_whether_its_caller_teaches_one_or_ten_of_it(): void
    {
        // The programs an earlier test of the run left are read too, so the programs taught are taken from the page the teachers read.
        $this->freezeTime();
        for ($made = 0; $made < 11; $made++) {
            $this->demandProgram();
        }
        $noneAs = $this->callers->signedIn($this->people->withSignIn());
        $this->app->make(SignInSessionRepository::class)->verifyFactor($noneAs['session'], SignInFactor::AuthenticatorCode);
        $read = fn (array $as): array => (array) $this->callOperation('GET', '/api/v1/programs?limit=11', headers: $as)->assertStatus(200)->json('items');
        $onPage = array_map(fn (mixed $item): Program => $this->stored(Program::class)->where('public_id', is_array($item) ? $item['id'] ?? null : null)->sole(), array_slice($read($noneAs['headers']), 0, 10));
        $this->assertCount(10, $onPage);
        [$one, $oneAs] = $this->teacherOf($onPage[0]);
        [$ten, $tenAs] = $this->teacherOf($onPage[1]);
        foreach ([...array_slice($onPage, 2), $onPage[0]] as $taught) {
            $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $taught, $ten));
        }
        $this->assertNotSame($one->id, $ten->id);
        $demandShown = static fn (array $items): int => count(array_filter($items, static fn (mixed $item): bool => is_array($item) && array_key_exists('demand', $item)));
        $this->assertSame([0, 1, 10], [$demandShown($read($noneAs['headers'])), $demandShown($read($oneAs)), $demandShown($read($tenAs))], 'Each is given the demand of the programs of the page they teach.');
        $cost = fn (array $as): int => $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/programs?limit=11', headers: $as)->assertStatus(200));

        $teachesOne = $cost($oneAs);
        $teachesTen = $cost($tenAs);

        $this->assertSame($teachesOne, $teachesTen, 'Ten programs taught cost what one does.');
    }

    public function test_a_teacher_without_a_live_second_factor_is_given_no_demand(): void
    {
        $program = $this->demandProgram();
        [$person] = $this->teacherOf($program);
        $notLive = $this->callers->signedIn($person, secondFactor: false)['headers'];

        $this->assertArrayNotHasKey('demand', $this->read($program, $notLive));
    }

    public function test_the_filters_keep_the_programs_that_need_a_teacher_are_unmet_demand_or_have_any_and_the_pages_stay_whole(): void
    {
        $needs = $this->demandProgram();
        foreach ([1, 2, 3] as $asking) {
            $this->asked($needs);
        }
        $unmet = $this->demandProgram();
        $this->filledClass($unmet, 24, 1);
        $this->filledClass($unmet, 48, 1);
        $quiet = $this->demandProgram();
        $this->travel(50)->hours();
        $admin = $this->demandAdmin();
        $mine = [$needs->public_id, $unmet->public_id, $quiet->public_id];

        $this->assertSame([$needs->public_id], $this->idsAmong($mine, 'needsTeacher=true', $admin));
        $this->assertSame([$unmet->public_id, $quiet->public_id], $this->idsAmong($mine, 'needsTeacher=false', $admin));
        $this->assertSame([$unmet->public_id], $this->idsAmong($mine, 'unmetDemand=true', $admin));
        $this->assertSame([$needs->public_id, $quiet->public_id], $this->idsAmong($mine, 'unmetDemand=false', $admin));
        $this->assertSame([], $this->idsAmong($mine, 'needsTeacher=true&unmetDemand=true', $admin));
        $this->assertSame([$needs->public_id, $unmet->public_id], $this->idsAmong($mine, 'hasDemand=true', $admin));
        $this->assertSame([$quiet->public_id], $this->idsAmong($mine, 'hasDemand=false', $admin));
    }

    public function test_the_filters_are_refused_to_a_teacher_and_a_member_and_each_refusal_is_counted(): void
    {
        $program = $this->demandProgram();
        [, $teacher] = $this->teacherOf($program);
        $memberPerson = $this->member();
        [, $member] = $this->signedIn(person: $memberPerson);

        foreach ([$teacher, $member] as $as) {
            foreach (['needsTeacher=true', 'unmetDemand=false', 'hasDemand=true'] as $filter) {
                $before = $this->refusalsCounted();
                $refused = $this->callOperation('GET', '/api/v1/programs?'.$filter, headers: $as)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsDemandView->value);
                $this->assertRespondsAsDeclared($refused);
                $this->assertSame($before + 1, $this->refusalsCounted());
            }
        }
        $this->callOperation('GET', '/api/v1/programs?needsTeacher=maybe', headers: $this->demandAdmin())->assertStatus(400);
    }

    /**
     * A program as reading it by its id gives it to a caller.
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
     * A program as the list gives it to a caller.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  Who calls.
     * @return array<string, mixed>
     */
    private function listed(Program $program, array $as): array
    {
        foreach ($this->items('', $as) as $item) {
            if ($item['id'] === $program->public_id) {
                return $item;
            }
        }
        $this->fail('The program is not listed.');
    }

    /**
     * The ids among some that the list gives with a filter, in the list's order, every page read two at a
     * time.
     *
     * @param  list<string>  $among  The program ids looked for.
     * @param  string  $filter  The filter of the query.
     * @param  array<string, string>  $as  Who calls.
     * @return list<string>
     */
    private function idsAmong(array $among, string $filter, array $as): array
    {
        $ids = array_values(array_filter(array_map(static fn (array $item): string => (string) $item['id'], $this->items($filter, $as, 2)), static fn (string $id): bool => in_array($id, $among, true)));
        $order = array_flip($among);
        usort($ids, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return $ids;
    }

    /**
     * Every program the list gives a caller, page by page.
     *
     * @param  string  $filter  The filter of the query.
     * @param  array<string, string>  $as  Who calls.
     * @param  int  $limit  How many a page holds.
     * @return list<array<string, mixed>>
     */
    private function items(string $filter, array $as, int $limit = 200): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/programs?limit='.$limit.($filter === '' ? '' : '&'.$filter).($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $page = (array) $response->json('items');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
            if ($cursor !== null) {
                $this->assertCount($limit, $page, 'A page before the last is full.');
            }
            foreach ($page as $item) {
                /** @var array<string, mixed> $item */
                $items[] = $item;
            }
        } while ($cursor !== null);

        return $items;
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
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
