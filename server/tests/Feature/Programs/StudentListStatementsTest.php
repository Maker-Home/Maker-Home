<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Programs\RosterScope;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What an instructor's list of people costs (docs/design.md EVT-1, API-5): the same number of statements
 * for one student as for thirty, since who is a student, what each row says and the classes of their fields
 * are each read once for the page.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class StudentListStatementsTest extends StudentsTestCase
{
    public function test_the_list_costs_the_same_for_one_student_and_for_thirty(): void
    {
        $this->freezeTime();
        $few = $this->instructorWith(1);
        $many = $this->instructorWith(30);

        $this->assertSame($this->statementsOf($few), $this->statementsOf($many));
    }

    /**
     * An instructor of classes of one program, with as many students registered for them.
     *
     * @param  int  $count  How many.
     * @return array{0: array<string, string>, 1: string} The instructor's headers, and the program's id.
     */
    private function instructorWith(int $count): array
    {
        [$session, $program] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $sessions = [$session];
        // A class seats ten.
        while (count($sessions) * 10 < $count) {
            $sessions[] = $this->aClass(programId: $program->public_id);
        }
        foreach ($sessions as $one) {
            $this->teach($one, [$instructor]);
        }
        for ($index = 0; $index < $count; $index++) {
            $this->registered($sessions[intdiv($index, 10)], $this->member(null));
        }

        return [$this->live($instructor), $program->public_id];
    }

    /**
     * How many statements the list ran for an instructor through their program, its second call.
     *
     * @param  array{0: array<string, string>, 1: string}  $instructor  The instructor's headers, and the program's id.
     */
    private function statementsOf(array $instructor): int
    {
        [$as, $programId] = $instructor;
        $path = '/api/v1/people?limit=100&registeredForProgramId='.$programId;
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $items = (array) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('items');
        $counted = $count;
        $this->assertGreaterThan(0, count($items));
        $this->assertTrue(array_reduce($items, fn (bool $all, mixed $item): bool => $all && is_array($item) && $this->stored(Person::class)->where('public_id', $item['id'])->exists(), true));

        return $counted;
    }
}
