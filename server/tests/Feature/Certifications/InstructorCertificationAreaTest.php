<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Area;
use App\Http\Requests\Programs\AddProgramInstructorRequest;
use App\Http\Requests\Programs\ChangeProgramRequest;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The area of the certification a class names for its teachers (docs/design.md CERT-11, CERT-1): it follows
 * the certifications the class grants, placed when it is made with the first instructor, when the class's
 * form sets what it grants, when a certification is given the class from its own side, and when a granted
 * one's area changes, an area's retirement among them. A change that names another area for it is refused.
 * The one-off script places those made before the rule, and moves nothing on a second run.
 */
final class InstructorCertificationAreaTest extends CertificationsTestCase
{
    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:set-instructor-certification-areas';

    /** @var array{person: Person, headers: array<string, string>} */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->keeper();
        $this->grantPermissions($this->admin['person'], self::everyPermissionOf([Area::Events]));
    }

    public function test_made_with_the_first_instructor_it_takes_the_area_of_what_the_class_grants(): void
    {
        $as = $this->admin['headers'];
        $shop = $this->area($as);
        $program = $this->program();
        $this->certification($as, ['areaId' => $shop, 'programId' => $program]);
        $this->certification($as, ['programId' => $program]);

        $this->addInstructor($program);

        $this->assertSame($shop, $this->areaOfTeachers($program), 'One with no area does not count against the area the others share.');
    }

    public function test_the_class_s_form_setting_what_it_grants_places_it(): void
    {
        $as = $this->admin['headers'];
        $shop = $this->area($as);
        $lab = $this->area($as);
        $program = $this->program();
        $saw = $this->certification($as, ['areaId' => $shop]);
        $solder = $this->certification($as, ['areaId' => $lab]);
        $this->addInstructor($program);
        $this->assertNull($this->areaOfTeachers($program), 'A class that grants nothing places it in no area.');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['grantedCertificationIds' => [$saw]], $as)->assertStatus(200);
        $this->assertSame($shop, $this->areaOfTeachers($program));

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['grantedCertificationIds' => [$saw, $solder]], $as)->assertStatus(200);
        $this->assertNull($this->areaOfTeachers($program), 'Grants in two areas place it in none.');
    }

    public function test_a_certification_given_the_class_from_its_own_side_places_it_and_the_class_it_left(): void
    {
        $as = $this->admin['headers'];
        $shop = $this->area($as);
        $program = $this->program();
        $other = $this->program();
        $saw = $this->certification($as, ['areaId' => $shop]);
        $this->addInstructor($program);
        $this->addInstructor($other);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$saw, ['programId' => $program], $as)->assertStatus(200);
        $this->assertSame($shop, $this->areaOfTeachers($program));

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$saw, ['programId' => $other], $as)->assertStatus(200);
        $this->assertSame($shop, $this->areaOfTeachers($other));
        $this->assertNull($this->areaOfTeachers($program), 'The class it left grants nothing now.');
    }

    public function test_a_granted_certification_s_area_changed_or_retired_moves_it(): void
    {
        $as = $this->admin['headers'];
        $shop = $this->area($as);
        $lab = $this->area($as);
        $yard = $this->area($as);
        $program = $this->program();
        $saw = $this->certification($as, ['areaId' => $shop, 'programId' => $program]);
        $this->addInstructor($program);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$saw, ['areaId' => $lab], $as)->assertStatus(200);
        $this->assertSame($lab, $this->areaOfTeachers($program));

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$lab.'?moveTo='.$yard, headers: $as)->assertStatus(200);
        $this->assertSame($yard, $this->areaOfTeachers($program), 'An area\'s retirement moves it where the rule puts it.');
    }

    public function test_a_change_naming_another_area_for_it_is_refused_and_its_own_area_sent_again_is_not(): void
    {
        $as = $this->admin['headers'];
        $shop = $this->area($as);
        $lab = $this->area($as);
        $program = $this->program();
        $this->certification($as, ['areaId' => $shop, 'programId' => $program]);
        $this->addInstructor($program);
        $teachers = $this->teachersOf($program);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$teachers, ['areaId' => $lab], $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['areaId']]]);
        $this->assertSame($shop, $this->areaOfTeachers($program));

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$teachers, ['name' => 'Saw teachers', 'areaId' => $shop], $as)->assertStatus(200)
            ->assertJsonPath('name', 'Saw teachers');
    }

    public function test_the_script_places_those_made_before_the_rule_and_a_second_run_moves_nothing(): void
    {
        $as = $this->admin['headers'];
        $shop = $this->area($as);
        $program = $this->program();
        $this->certification($as, ['areaId' => $shop, 'programId' => $program]);
        $this->addInstructor($program);
        $teachers = $this->teachersOf($program);
        $placed = $this->stored(Certification::class)->where('public_id', $teachers)->sole();
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $placed->forceFill(['area_id' => null])->save()));
        $shopName = (string) $this->stored(AreaRecord::class)->where('public_id', $shop)->value('name');

        [$dryExit, $dryOutput] = $this->runCommand(self::COMMAND);
        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString($teachers, $dryOutput);
        $this->assertStringContainsString($shopName, $dryOutput);
        $this->assertNull($this->areaOfTeachers($program), 'A dry run writes nothing.');

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--dry-run' => 'no', '--for' => $this->admin['person']->public_id]);
        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/Moved [1-9]\d*, unchanged \d+\./', $output);
        $this->assertSame($shop, $this->areaOfTeachers($program));

        [$again, $againOutput] = $this->runCommand(self::COMMAND, ['--dry-run' => 'no', '--for' => $this->admin['person']->public_id]);
        $this->assertSame(0, $again, $againOutput);
        $this->assertStringContainsString('Nothing to change.', $againOutput);
        $this->assertStringContainsString('To move 0, unchanged ', $againOutput);
    }

    /**
     * Call an operation, as the base class does, forgetting the program's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ChangeProgramRequest::class);
        $this->app->forgetInstance(AddProgramInstructorRequest::class);

        return $response;
    }

    /**
     * Add a new person to a class's instructors, through the operation.
     *
     * @param  string  $program  The class's id.
     */
    private function addInstructor(string $program): void
    {
        $this->callOperationFromRead('POST', '/api/v1/programs/'.$program.'/instructors', ['personId' => $this->people->person()->public_id], $this->admin['headers'])->assertStatus(200);
    }

    /**
     * The id of the certification a class names for its teachers.
     *
     * @param  string  $program  The class's id.
     */
    private function teachersOf(string $program): string
    {
        $key = $this->stored(Program::class)->where('public_id', $program)->value('instructor_certification_id');

        return (string) $this->stored(Certification::class)->whereKey($key)->value('public_id');
    }

    /**
     * The id of the area the certification a class names for its teachers belongs to; null for none.
     *
     * @param  string  $program  The class's id.
     */
    private function areaOfTeachers(string $program): ?string
    {
        $area = $this->stored(Certification::class)->where('public_id', $this->teachersOf($program))->value('area_id');

        return $area === null ? null : (string) $this->stored(AreaRecord::class)->whereKey($area)->value('public_id');
    }
}
