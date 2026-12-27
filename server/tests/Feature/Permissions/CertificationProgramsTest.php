<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\Programs;
use App\Support\PublicIdGenerator;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What a certification's read says of the programs that require it, to every caller by their audience, in the same
 * statements however many, and the programs whose instructors hold it, listPrograms' filter, to a caller who reads
 * every program alone (CERT-2, CERT-5, CERT-11, EVT-17, SEC-10).
 */
final class CertificationProgramsTest extends RoleNeedsTestCase
{
    public function test_each_caller_is_given_the_programs_they_may_see_and_the_instructor_programs_only_where_they_read_every_program(): void
    {
        $certification = $this->carrying([]);
        $programs = $this->app->make(ProgramFixture::class);
        $forEveryone = $programs->withTwoPrices();
        $forMembers = $programs->forMembers();
        $retired = $programs->forMembers();
        $this->require($certification, [$forEveryone, $forMembers, $retired]);
        $taught = $this->programTaughtBy($certification);
        $retiredInstructors = $this->carrying([]);
        $this->retire($this->programTaughtBy($retiredInstructors));
        $this->retire($retired);
        $path = '/api/v1/certifications/'.$certification->public_id;
        $all = self::byName([$forEveryone, $forMembers]);
        $instructors = [$taught->public_id];
        $teaching = '/api/v1/programs?instructorCertificationId='.$certification->public_id;

        [$admin, $adminAs] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [, $programReader] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsProgramView]);
        [, $programManager] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $everyProgram = [
            'a system admin' => $adminAs,
            'an admin who reads every program' => $programReader,
            'an admin who manages every program' => $programManager,
            'a personal token' => $this->callers->withPersonalToken($admin)['headers'],
            'an integration key that reads every program' => KeysAlone::headers($this->key([Permission::CertificationsCertificationView, Permission::EventsProgramView])),
        ];
        foreach ($everyProgram as $who => $as) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame($all, self::programs($read, 'requiredBy.programs'), "{$who}: every program not retired.");
            $this->assertSame($instructors, self::ids($this->callOperation('GET', $teaching, headers: $as)->assertStatus(200)), "{$who}: the programs whose instructors hold it.");
        }
        $this->callOperation('GET', '/api/v1/certifications/'.$retiredInstructors->public_id, headers: $adminAs)->assertStatus(200)->assertJsonPath('requiredBy.programs', []);
        $this->assertSame([], self::ids($this->callOperation('GET', '/api/v1/programs?instructorCertificationId='.$retiredInstructors->public_id, headers: $adminAs)->assertStatus(200)), 'A retired program is not listed.');
        $this->assertSame([], self::ids($this->callOperation('GET', '/api/v1/programs?instructorCertificationId='.$this->app->make(PublicIdGenerator::class)->next()->value, headers: $adminAs)->assertStatus(200)), 'An id of no certification lists nothing.');

        [, $nonmember] = $this->signedIn([Permission::CertificationsCertificationView]);
        [, $member] = $this->signedIn([Permission::CertificationsCertificationView], $this->app->make(AccessCheckFixture::class)->inGoodStanding());
        $fewer = [
            'an admin who is not a member' => [$nonmember, [self::summary($forEveryone)]],
            'an admin who is a member' => [$member, $all],
            'an integration key that does not read programs' => [KeysAlone::headers($this->key([Permission::CertificationsCertificationView])), []],
        ];
        foreach ($fewer as $who => [$as, $expected]) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame($expected, self::programs($read, 'requiredBy.programs'), "{$who}: the programs of an audience they can come to.");
            $this->callOperation('GET', $teaching, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }

        $narrowed = $this->callOperation('GET', $path, headers: $this->callers->withPersonalToken($admin, [TokenScope::CertificationsRead, TokenScope::RolePowers])['headers'])->assertStatus(200);
        $this->assertSame([], $narrowed->json('requiredBy.programs'), 'A token its person narrowed to certifications is given what that choice keeps: no program.');
        $this->callOperation('GET', $path, headers: $this->callers->signedIn($this->people->person())['headers'])->assertStatus(403);
        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', $teaching)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_read_costs_the_same_statements_however_many_programs_require_it(): void
    {
        [, $as] = $this->signedIn([Permission::CertificationsCertificationView]);
        [, $everyProgram] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsProgramView]);
        $programs = $this->app->make(ProgramFixture::class);
        $few = $this->carrying([]);
        $this->require($few, [$programs->withTwoPrices()]);
        $this->programTaughtBy($few);
        $many = $this->carrying([]);
        $this->require($many, [$programs->withTwoPrices(), $programs->withTwoPrices(), $programs->forMembers(), $programs->forMembers()]);
        $this->programTaughtBy($many);

        foreach (['a caller who reads every program' => $everyProgram, 'one who reads those of an audience' => $as] as $who => $headers) {
            $counts = [];
            foreach ([$few, $many] as $certification) {
                $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $headers)->assertStatus(200);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $headers)->assertStatus(200);
                $counts[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            $this->assertSame($counts[0], $counts[1], "{$who}: the same statements for one program as for several.");
        }
    }

    /**
     * Set the programs that require a certification before registering.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Program>  $programs  The programs.
     */
    private function require(Certification $certification, array $programs): void
    {
        foreach ($programs as $program) {
            $this->app->make(ProgramCertifications::class)->setRequired($program, [$certification]);
        }
    }

    /**
     * Retire a program.
     *
     * @param  Program  $program  The program.
     */
    private function retire(Program $program): void
    {
        DB::transaction(fn (): Program => $this->app->make(Programs::class)->retire($program));
    }

    /**
     * A program as the answer names it.
     *
     * @param  Program  $program  The program.
     * @return array{id: string, name: string}
     */
    private static function summary(Program $program): array
    {
        return ['id' => $program->public_id, 'name' => $program->name];
    }

    /**
     * Some programs as the answer names them, in name order.
     *
     * @param  list<Program>  $programs  The programs.
     * @return list<array{id: string, name: string}>
     */
    private static function byName(array $programs): array
    {
        usort($programs, static fn (Program $one, Program $other): int => strcasecmp($one->name, $other->name));

        return array_map(self::summary(...), $programs);
    }

    /**
     * The ids of the programs a page of the list gives.
     *
     * @param  TestResponse<Response>  $list  The list's answer.
     * @return list<string>
     */
    private static function ids(TestResponse $list): array
    {
        return array_values(array_map(static fn (array $program): string => (string) $program['id'], (array) $list->json('items')));
    }

    /**
     * The programs at a path of a read, without their tags.
     *
     * @param  TestResponse<Response>  $read  The read.
     * @param  string  $path  The path of the field.
     */
    private static function programs(TestResponse $read, string $path): mixed
    {
        return ApiTestCase::withoutTags($read->json($path));
    }
}
