<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Sessions\ProgramRepository;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRecords;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A class is recorded only when it is still over once its lock is held (docs/design.md EVT-1): the
 * scheduled job finds a class over, and it may be moved to come before the job holds the class. The
 * record reads its end again, finds the class not over, and leaves it unrecorded, so it goes on
 * following its program.
 */
final class SessionRecordedOnlyWhenOverTest extends SessionsTestCase
{
    public function test_a_class_moved_to_come_after_it_was_found_over_is_not_recorded(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('Moved to come', [$this->ground->category()], self::elsewhere(), $this->at(-3), ['programId' => $program->id], publish: false);
        $found = $this->stored(Session::class)->whereKey($session->id)->sole();
        $later = CarbonImmutable::instance($this->at(5));
        DB::transaction(function () use ($session, $later): void {
            $moved = $this->stored(Session::class)->whereKey($session->id)->sole();
            $moved->starts_at = $later;
            $moved->ends_at = $later->addHours(2);
            $moved->save();
        });

        $recorded = DB::transaction(fn (): bool => $this->app->make(SessionRecords::class)->record($found, $this->getDetails($found)));

        $this->assertFalse($recorded);
        $this->assertNull($this->fresh($session)->recorded_at, 'A class moved to come is not recorded.');
    }

    public function test_a_class_that_is_still_over_is_recorded(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('Over', [$this->ground->category()], self::elsewhere(), $this->at(-3), ['programId' => $program->id], publish: false);
        $found = $this->stored(Session::class)->whereKey($session->id)->sole();

        $recorded = DB::transaction(fn (): bool => $this->app->make(SessionRecords::class)->record($found, $this->getDetails($found)));

        $this->assertTrue($recorded);
        $this->assertNotNull($this->fresh($session)->recorded_at);
    }

    /**
     * The program of a class, as the record reads it.
     *
     * @param  Session  $session  The class.
     * @return ProgramDetails Its program, as it stands.
     */
    private function getDetails(Session $session): ProgramDetails
    {
        $key = (int) $session->program_id;

        return $this->app->make(ProgramRepository::class)->getByKeys([$key])[$key];
    }
}
