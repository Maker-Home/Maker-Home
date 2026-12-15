<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\NoShows\RegistrationBlockState;
use App\Jobs\NoShows\SendBlockedRegistrationNotice;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Services\Sessions\SessionDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\WalkInsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of a block from registering at each way to register (docs/design.md EVT-21,
 * EVT-12, EVT-4, EVT-40): blocks recorded as an admin's decision will write them, each for a no-show of a
 * free session of its own, and the email to an address refused worked as the worker works it.
 */
abstract class BlockedRegisteringTestCase extends WalkInsTestCase
{
    /** The words an address refused for a block is answered with, and nothing more. */
    protected const string ADDRESS_WORDS = 'We can\'t register this address online. Please contact us.';

    /** The last job on the queue before the test began, so a test works only the jobs it pushed. */
    private int $jobsBefore = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
    }

    /**
     * Record a block of a person, in a state, for a registration of theirs at a free session of its own: an
     * approved one from an hour ago until the start of the organization's day some days on, and one ended
     * early ending a minute ago.
     *
     * @param  Person  $person  Whom it blocks.
     * @param  string  $state  `approved`, `endedEarly`, `pending`, `declined` or `withdrawn`.
     * @param  int  $days  How many days on an approved block ends.
     */
    protected function block(Person $person, string $state = 'approved', int $days = 5): RegistrationBlock
    {
        $registration = $this->registrations->registered($this->openClass(seats: 5, nonmember: 0, member: 0), $person)->registrations[0];
        $admin = $this->people->withSignIn();
        $sessionDays = $this->app->make(SessionDays::class);
        $now = CarbonImmutable::now()->startOfSecond();
        $ends = CarbonImmutable::instance($sessionDays->startOf($sessionDays->dayOf($now->addDays($days))));
        $values = match ($state) {
            'approved' => ['state' => RegistrationBlockState::Approved, 'decided_by_person_id' => $admin->id, 'decided_at' => $now, 'days' => $days, 'starts_at' => $now->subHour(), 'ends_at' => $ends],
            'endedEarly' => ['state' => RegistrationBlockState::Approved, 'decided_by_person_id' => $admin->id, 'decided_at' => $now->subDay(), 'days' => $days, 'starts_at' => $now->subDay(), 'ends_at' => $now->subMinute(), 'ended_by_person_id' => $admin->id, 'end_reason' => 'Talked it through.'],
            'pending' => ['state' => RegistrationBlockState::Pending],
            'declined' => ['state' => RegistrationBlockState::Declined, 'decided_by_person_id' => $admin->id, 'decided_at' => $now, 'decline_reason' => 'A first slip.'],
            'withdrawn' => ['state' => RegistrationBlockState::Withdrawn, 'decided_at' => $now],
            default => throw new \LogicException("No block state {$state}."),
        };

        return DB::transaction(static function () use ($person, $registration, $values): RegistrationBlock {
            $block = new RegistrationBlock(['person_id' => $person->id, 'registration_id' => $registration->id, ...$values]);
            $block->save();

            return $block;
        });
    }

    /**
     * The organization's day a block ends on, as a refusal and the email write it.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    protected function dayOf(RegistrationBlock $block): string
    {
        $this->assertNotNull($block->ends_at);

        return $this->app->make(SessionDays::class)->local($block->ends_at)->format('l, F j');
    }

    /**
     * Work the emails to addresses refused that the test pushed, as the worker would, each outside any
     * transaction, and take them off the queue.
     *
     * @return int How many were worked.
     */
    protected function workBlockedNotices(): int
    {
        $worked = 0;
        foreach (DB::table('jobs')->where('id', '>', $this->jobsBefore)->where('payload', 'like', '%SendBlockedRegistrationNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendBlockedRegistrationNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->assertInstanceOf(SendBlockedRegistrationNotice::class, $job);
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendBlockedRegistrationNotice'), fn (): mixed => $this->app->call([$job, 'handle']));
            $worked++;
        }

        return $worked;
    }
}
