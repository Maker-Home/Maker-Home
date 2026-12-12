<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Enums\NoShows\RegistrationBlockState;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\NoShows\NoShowReferenceHolder;
use App\Services\NoShows\NoShowSettling;
use App\Services\NoShows\NoShowsTable;
use App\Support\NoShows\NoShowSettings;
use App\Support\People\PersonMerge;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * What the no-shows' records answer and how they live beside the rest (docs/design.md EVT-21, MEM-14): a
 * block holds from its start and not at its end, the one ending last answered where several hold; each
 * setting's check; a merge carries the blocks and the no-show's people, withdrawing the waiting block of
 * the person merged where the person kept has one; and while the migration is pending, attendance is
 * submitted, nobody has a no-show, nothing holds and a merge moves nothing of them.
 */
final class NoShowRecordsTest extends NoShowsTestCase
{
    public function test_a_block_holds_from_its_start_and_not_at_its_end_and_the_one_ending_last_is_answered(): void
    {
        $person = $this->member();
        $first = $this->registered($this->aClass(3), $person);
        $second = $this->registered($this->aClass(10), $person);
        $start = CarbonImmutable::now()->addHour()->startOfSecond();
        $this->approved($person, $first, $start, $start->addDays(30));
        $this->assertSame([], $this->app->make(RegistrationBlocks::class)->getActiveAt([$person->id], $start->subSecond()));
        $this->assertSame($first->id, $this->app->make(RegistrationBlocks::class)->getActiveAt([$person->id], $start)[$person->id]->event_registration_id);
        $this->assertSame([], $this->app->make(RegistrationBlocks::class)->getActiveAt([$person->id], $start->addDays(30)), 'Its end counts as over.');

        $this->approved($person, $second, $start->addDays(1), $start->addDays(60));

        $this->assertSame($second->id, $this->app->make(RegistrationBlocks::class)->getActiveAt([$person->id], $start->addDays(2))[$person->id]->event_registration_id);
    }

    public function test_each_setting_is_checked_as_it_is_written(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(NoShowSettings::WINDOW_DAYS, 1));
        $this->assertNotNull($checks->problem(NoShowSettings::WINDOW_DAYS, 0));
        $this->assertNull($checks->problem(NoShowSettings::BLOCK_DAYS, [7, 7, 365]));
        $this->assertNotNull($checks->problem(NoShowSettings::BLOCK_DAYS, []));
        $this->assertNotNull($checks->problem(NoShowSettings::BLOCK_DAYS, [60, 30]));
        $this->assertNotNull($checks->problem(NoShowSettings::BLOCK_DAYS, [366]));
    }

    public function test_a_merge_carries_the_blocks_and_who_acknowledged_withdrawing_the_waiting_block_of_the_person_merged(): void
    {
        $merged = $this->member();
        $kept = $this->member();
        $classes = [$this->aClass(3), $this->aClass(10)];
        foreach ($classes as $class) {
            $this->registered($class, $merged);
            $this->registered($class, $kept);
        }
        foreach ($classes as $class) {
            $this->submit($class);
        }
        $acknowledged = $this->stored(Registration::class)->where('person_id', $kept->id)->orderBy('id')->firstOrFail();
        DB::transaction(static function () use ($acknowledged, $merged): void {
            $acknowledged->fill(['no_show_acknowledged_at' => now(), 'no_show_acknowledged_by_person_id' => $merged->id]);
            $acknowledged->save();
        });
        $waiting = $this->stored(RegistrationBlock::class)->where('person_id', $merged->id)->sole();
        $holder = $this->app->make(NoShowReferenceHolder::class);

        $this->assertNull($holder->checkMerge(new PersonMerge($merged, $kept, null)));
        DB::transaction(static function () use ($holder, $merged, $kept): void {
            $holder->moveReferences(new PersonMerge($merged, $kept, null));
        });

        $moved = $this->stored(RegistrationBlock::class)->whereKey($waiting->id)->sole();
        $this->assertSame([$kept->id, RegistrationBlockState::Withdrawn], [$moved->person_id, $moved->state]);
        $this->assertSame(1, $this->stored(RegistrationBlock::class)->where('person_id', $kept->id)->where('state', 'pending')->count());
        $this->assertSame($kept->id, $this->stored(Registration::class)->whereKey($acknowledged->id)->sole()->no_show_acknowledged_by_person_id);
    }

    public function test_while_the_migration_is_pending_attendance_is_submitted_and_nobody_has_a_no_show_a_block_or_a_move(): void
    {
        $person = $this->member();
        $class = $this->aClass(3);
        $this->registered($class, $person);
        $other = $this->member();
        $meetings = $this->meetings($class);
        $this->travelTo($meetings[0]->starts_at);
        $admin = $this->admin();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE registration_blocks');
                DB::statement('ALTER TABLE event_registrations DROP COLUMN no_show_acknowledged_at, DROP COLUMN no_show_acknowledged_by_person_id, DROP COLUMN no_show_excused_at, DROP COLUMN no_show_excused_by_person_id, DROP COLUMN no_show_excuse_reason');
            });
            $this->swap(NoShowsTable::class, new NoShowsTable($this->app->make(ConnectionResolverInterface::class)));
            foreach ([NoShows::class, RegistrationBlocks::class, NoShowSettling::class, NoShowReferenceHolder::class] as $holdsTable) {
                $this->app->forgetInstance($holdsTable);
            }

            $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/submitAttendance', headers: $admin)->assertStatus(200);
            $this->app->make(NoShowSettling::class)->settle($class->public_id, null);

            $this->assertSame([$person->id => []], $this->app->make(NoShows::class)->getByPerson([$person]));
            $this->assertNull($this->app->make(NoShows::class)->findWarning($person));
            $this->assertSame([], $this->app->make(RegistrationBlocks::class)->getActiveAt([$person->id], CarbonImmutable::now()));
            $this->app->make(NoShowReferenceHolder::class)->moveReferences(new PersonMerge($person, $other, null));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Record a block approved, as an admin's approval will write it.
     *
     * @param  Person  $person  Whom it blocks.
     * @param  Registration  $registration  The no-show that called for it.
     * @param  CarbonImmutable  $start  When it starts.
     * @param  CarbonImmutable  $end  When it ends.
     */
    private function approved(Person $person, Registration $registration, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $admin = $this->member(null);
        DB::transaction(static function () use ($person, $registration, $start, $end, $admin): void {
            (new RegistrationBlock([
                'person_id' => $person->id,
                'event_registration_id' => $registration->id,
                'state' => RegistrationBlockState::Approved,
                'decided_by_person_id' => $admin->id,
                'decided_at' => CarbonImmutable::now(),
                'days' => (int) $start->diffInDays($end),
                'starts_at' => $start,
                'ends_at' => $end,
            ]))->save();
        });
    }
}
