<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Enums\Catalogue\Permission;
use App\Jobs\NoShows\SendNoShowNotice;
use App\Jobs\NoShows\SendRegistrationBlockNotice;
use App\Jobs\NoShows\SettleNoShows;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\NoShows\NoShow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the no-shows' tests (docs/design.md EVT-21): classes of ten seats for members, a person
 * registered and confirmed who does not come, the session's attendance submitted through the API by an admin
 * who takes attendance and manages events, at its start, and the jobs worked as the
 * worker works them. Check-in opens 60 minutes before a class, so the clock is set to each session's start.
 */
abstract class NoShowsTestCase extends AttendanceTestCase
{
    /** The last job on the queue before the test began, so a test works only the jobs it pushed. */
    private int $jobsBefore = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
    }

    /**
     * Work the no-shows' jobs the test pushed, as the worker would, each outside any transaction, the
     * oldest first, until none is left.
     *
     * @return int How many were worked.
     */
    protected function workNoShows(): int
    {
        $worked = 0;
        while (($row = DB::table('jobs')->where('id', '>', $this->jobsBefore)->where(static function (Builder $query): void {
            $query->where('payload', 'like', '%SettleNoShows%')->orWhere('payload', 'like', '%SendNoShowNotice%')->orWhere('payload', 'like', '%SendRegistrationBlockNotice%');
        })->orderBy('id')->first(['id', 'payload'])) !== null) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SettleNoShows::class, SendNoShowNotice::class, SendRegistrationBlockNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            $handle = [$job, 'handle'];
            $this->assertIsCallable($handle);
            $this->actors->actingAs(FakeActorContext::job('queuedJob:noShows'), fn (): mixed => $this->app->call($handle));
            $worked++;
        }

        return $worked;
    }

    /**
     * Submit a session's attendance through the API, at its start, as an admin who
     * takes attendance and manages events, and work the jobs it pushed.
     *
     * @param  Session  $session  The class.
     */
    protected function submit(Session $session): void
    {
        $this->travelTo($session->starts_at);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $this->admin())->assertStatus(200);
        $this->workNoShows();
    }

    /**
     * The headers of an admin who takes attendance and manages sessions, signed in now.
     *
     * @return array<string, string>
     */
    protected function admin(): array
    {
        return $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate], person: $this->member(null))[1];
    }

    /**
     * The person's ladder, as the contract answers it.
     *
     * @param  Person  $person  The person.
     * @return list<NoShow>
     */
    protected function ladderOf(Person $person): array
    {
        return $this->app->make(NoShows::class)->getByPerson([$person])[$person->id];
    }

    /**
     * Each no-show of the person's ladder as its registration's key, whether it counts and its step.
     *
     * @param  Person  $person  The person.
     * @return list<array{0: int, 1: bool, 2: ?int}>
     */
    protected function steps(Person $person): array
    {
        return array_map(static fn (NoShow $noShow): array => [$noShow->registration->id, $noShow->counts, $noShow->step], $this->ladderOf($person));
    }

    /**
     * The person's blocks as each one's registration key and state, the oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<array{0: int, 1: string}>
     */
    protected function blocksOf(Person $person): array
    {
        return array_values(array_map(static fn (RegistrationBlock $block): array => [$block->registration_id, $block->state->value], $this->stored(RegistrationBlock::class)->where('person_id', $person->id)->orderBy('id')->get()->all()));
    }

    /**
     * Excuse a no-show as an admin's decision will, writing its columns.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $by  The admin.
     */
    protected function excuse(Registration $registration, Person $by): void
    {
        DB::transaction(function () use ($registration, $by): void {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $stored->fill(['no_show_excused_at' => now(), 'no_show_excused_by_person_id' => $by->id, 'no_show_excuse_reason' => 'Was in hospital that day.']);
            $stored->save();
        });
    }
}
