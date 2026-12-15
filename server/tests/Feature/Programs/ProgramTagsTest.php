<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Programs\Program;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Sessions\InstructorSessionActsTestCase;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a program take its tag (docs/design.md API-26, EVT-1, EVT-17, EVT-38), the clock stopped, and a
 * change of one of its instructors takes the tag of that instructor's line in the program's list: each is
 * refused from a tag another admin's change moved past, with nothing written and no audit entry, and taken
 * from the current one, answering the program, or the line, with its new tag. Its next session, worked out from
 * its classes, leaves the tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ProgramTagsTest extends InstructorSessionActsTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramTextEdit, Permission::EventsProgramInstructorEdit,
        Permission::EventsProgramInstructorView, Permission::MembersPersonView,
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_each_write_of_a_program_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertStaleRefusedAndCurrentTakenAsSent($this->writes($as), $as);
    }

    public function test_its_next_class_is_worked_out_at_each_read_and_leaves_the_tag(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $program = $this->ground->membersProgram($this->money(0), 10);
        $this->aClass(10, programId: $program->id);
        $read = '/api/v1/programs/'.$program->id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->aClass(4, programId: $program->id);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('nextSession'), $after->json('nextSession'), 'A class of it sooner was made.');
        $moved = array_keys(array_filter((array) $after->json(), static fn (mixed $value, string $field): bool => $field !== 'etag' && $value !== ($before->json()[$field] ?? null), ARRAY_FILTER_USE_BOTH));
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Moved: '.implode(', ', $moved));
    }

    /**
     * Each guarded write of a program, on a program of its own.
     *
     * @param  array<string, string>  $as  The admin who makes them.
     * @return array<string, \Closure(): array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: \Closure(): void, stored: \Closure(): mixed, send?: \Closure(array<string, string>): TestResponse<Response>}>
     */
    private function writes(array $as): array
    {
        $on = fn (string $method, string $suffix, ?array $body, ?Program $program = null): \Closure => function () use ($method, $suffix, $body, $program, $as): array {
            $program ??= $this->programOf($this->aClass());
            $read = '/api/v1/programs/'.$program->public_id;

            return [
                'method' => $method,
                'uri' => $read.$suffix,
                'body' => $body,
                'meanwhile' => function () use ($read, $as): void {
                    $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed meanwhile '.bin2hex(random_bytes(3))], $as)->assertStatus(200);
                },
                'stored' => static fn (): array => [(array) DB::table('programs')->where('id', $program->id)->first(), DB::table('program_pictures')->where('program_id', $program->id)->count()],
            ];
        };

        return [
            'changeProgram' => $on('PATCH', '', ['name' => 'Woodshop basics '.bin2hex(random_bytes(3))]),
            'changeProgramText' => $on('PATCH', '/text', ['description' => 'Wear closed shoes.']),
            'retireProgram' => $on('DELETE', '', null),
            'setProgramPicture' => function () use ($on): array {
                $write = $on('PUT', '/picture', null)();

                return [...$write, 'send' => fn (array $headers): TestResponse => $this->callOperationWithBody('PUT', $write['uri'], self::png(), 'image/png', $headers)];
            },
            'removeProgramPicture' => function () use ($on, $as): array {
                $program = $this->programOf($this->aClass());
                $this->setProgramPicture($program, $as)->assertStatus(200);

                return $on('DELETE', '/picture', null, $program)();
            },
            'changeProgramInstructor' => function (): array {
                [$session, $teacher] = $this->taughtClass();
                $program = $this->programOf($session);

                return [
                    'method' => 'PATCH',
                    'uri' => '/api/v1/programs/'.$program->public_id.'/instructors/'.$teacher->public_id,
                    'body' => ['active' => false],
                    'meanwhile' => function () use ($teacher): void {
                        $this->rename($teacher);
                    },
                    'stored' => static fn (): array => DB::table('program_active_instructors')->where('program_id', $program->id)->where('person_id', $teacher->id)->get()->map(static fn (object $row): array => (array) $row)->all(),
                ];
            },
        ];
    }

    /**
     * Rename a person, as another admin would, so the records that name them move their tags.
     *
     * @param  Person  $person  The person.
     */
    private function rename(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            $stored = $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
            $stored->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $stored->save();
        });
    }
}
