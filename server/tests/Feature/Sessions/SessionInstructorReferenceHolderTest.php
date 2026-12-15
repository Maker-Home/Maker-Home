<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Sessions\SessionInstructorReferenceHolder;
use App\Services\Sessions\SessionInstructors;
use App\Support\People\PersonMerge;
use Illuminate\Support\Facades\DB;

/**
 * Who teaches each event as a holder of references to people, on its own (docs/design.md MEM-14, EVT-11):
 * nothing of it stands in a merge's way; a merge moves each class the person merged teaches to the
 * person kept and removes the row where the person kept teaches it already; and another person's rows
 * stay.
 */
final class SessionInstructorReferenceHolderTest extends SessionsTestCase
{
    public function test_a_merge_moves_each_class_to_the_person_kept_once_and_leaves_another_persons(): void
    {
        $from = $this->people->person();
        $to = $this->people->person();
        $other = $this->people->person();
        $onlyFrom = $this->aClass(2);
        $both = $this->aClass(5);
        $this->onProgramList($onlyFrom, [$from, $other]);
        $this->onProgramList($both, [$from, $to]);
        $instructors = $this->app->make(SessionInstructors::class);
        $this->assertTrue($instructors->set($onlyFrom, [$from, $other]));
        $this->assertTrue($instructors->set($both, [$from, $to]));
        $holder = $this->app->make(SessionInstructorReferenceHolder::class);
        $merge = new PersonMerge($from, $to, null);

        $this->assertNull($holder->checkMerge($merge));
        DB::transaction(static function () use ($holder, $merge): void {
            $holder->moveReferences($merge);
        });

        $rows = fn (Session $session): array => $this->stored(SessionInstructor::class)->where('session_id', $session->id)->orderBy('person_id')->pluck('person_id')->map(intval(...))->all();
        $this->assertSame([$to->id, $other->id], $rows($onlyFrom), 'The class moves to the person kept, and another person keeps theirs.');
        $this->assertSame([$to->id], $rows($both), 'A class both taught is taught once.');
        $this->assertSame(0, $this->stored(SessionInstructor::class)->where('person_id', $from->id)->count());
    }

    /**
     * A published session open to everyone, some days from now.
     *
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(int $days): Session
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));

        return $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at($days), ['programId' => $program->id]);
    }
}
