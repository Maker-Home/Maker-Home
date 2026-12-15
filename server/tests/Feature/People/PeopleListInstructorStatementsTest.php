<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Programs\RosterScope;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Programs\StudentsTestCase;

/**
 * What an instructor's list of people costs (docs/design.md ADM-1, PRM-15): the same statements for six
 * students as for two, since whether the caller reaches each row's person is worked out for the page at
 * once, from the relationships and program limits read for it, and no row's person is looked up again.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing
 * runs: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PeopleListInstructorStatementsTest extends StudentsTestCase
{
    /** The list, as an instructor reads it. */
    private const string PATH = '/api/v1/people?limit=50';

    public function test_six_students_cost_the_same_statements_as_two(): void
    {
        $this->freezeTime();
        [$session] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $as = $this->live($instructor);
        foreach ([1, 2] as $each) {
            $this->registered($session, $this->member(null));
        }
        $this->callOperation('GET', self::PATH, headers: $as)->assertStatus(200);

        $two = $this->statementsOf(fn (): mixed => $this->callOperation('GET', self::PATH, headers: $as)->assertStatus(200)->assertJsonCount(2, 'items'));
        foreach ([1, 2, 3, 4] as $each) {
            $this->registered($session, $this->member(null));
        }
        $six = $this->statementsOf(fn (): mixed => $this->callOperation('GET', self::PATH, headers: $as)->assertStatus(200)->assertJsonCount(6, 'items'));

        $this->assertSame($two, $six, 'Six students cost what two do.');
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
