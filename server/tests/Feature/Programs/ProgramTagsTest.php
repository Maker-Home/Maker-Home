<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Sessions\InstructorSessionActsTestCase;

/**
 * The writes of a program take its tag (API-26, EVT-1, EVT-17, EVT-38), the clock stopped, and a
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
}
