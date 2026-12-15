<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Sessions\Attendance;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\AttendanceReader;
use App\Services\Registrations\Registrations;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Tests\Feature\Registrations\OnItsWayTestCase;

/**
 * What a registration an import brought stands for here (docs/design.md MIG-23, CERT-5, EVT-31): one in a
 * class passed over for attendance is never a certification on its way, so its person is refused a later
 * class that requires it as anyone without it is, while one brought to a class still to come is on its way
 * as any registration; being brought ends its person's place on the session's waitlist, so a seat that frees
 * later goes to the next in line; and once attendance is submitted for a passed-over event, a brought
 * registration not checked in is no no-show, while one made here follows the rule every registration has.
 */
final class BroughtRegistrationStandingTest extends OnItsWayTestCase
{
    public function test_a_brought_registration_in_a_passed_over_class_is_no_certification_on_its_way(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 1);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        $without = $this->member();
        $this->travel(3)->days();
        $this->asImport(function () use ($earlier, $member): void {
            $this->bring($earlier, $member);
            $this->app->make(AttendanceDueAnnouncements::class)->passOver($earlier);
        });

        $refused = $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $anyone = $this->register($without, $later, $this->signedIn(person: $without)[1])->assertStatus(422);

        $this->assertSame($anyone->json('error.message'), $refused->json('error.message'), 'The words any person without it gets.');
    }

    public function test_a_brought_registration_to_a_class_still_to_come_is_a_certification_on_its_way(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        $this->asImport(function () use ($earlier, $member): void {
            $this->bring($earlier, $member);
        });

        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);
    }

    public function test_being_brought_ends_the_persons_place_on_the_waitlist_and_a_seat_freed_later_goes_to_the_next_in_line(): void
    {
        [$session, $made] = $this->fullClass(2);
        $brought = $this->member();
        $next = $this->member();
        $broughtPlace = (string) $this->join($session, [], $this->signedIn(person: $brought)[1])->assertStatus(201)->json('id');
        $nextPlace = (string) $this->join($session, [], $this->signedIn(person: $next)[1])->assertStatus(201)->json('id');

        $this->asImport(function () use ($session, $brought): void {
            $this->bring($session, $brought);
        });

        $ended = $this->entry($broughtPlace);
        $this->assertSame(['accepted', null], [$ended->ended_as?->value, $ended->ended_by_person_id], 'Ended as accepted, by the system.');
        $this->cancelOne($made[0]);
        $this->cancelOne($made[1]);
        $this->offerSeats();
        $this->assertNotNull($this->entry($nextPlace)->offer_expires_at, 'The seat is offered to the next in line.');
        $this->assertNull($this->entry($broughtPlace)->offer_expires_at, 'Not to the person brought.');
    }

    public function test_attendance_submitted_for_a_passed_over_event_makes_no_no_show_of_a_brought_registration(): void
    {
        $session = $this->classOf($this->program(), 1);
        $here = $this->registrations->registered($session, $this->member())->registrations[0];
        $member = $this->member();
        $brought = null;
        $this->asImport(function () use ($session, $member, &$brought): void {
            $brought = $this->bring($session, $member);
            $this->app->make(AttendanceDueAnnouncements::class)->passOver($session);
        });
        $this->assertInstanceOf(Registration::class, $brought);

        $this->submit($session);

        $answers = $this->app->make(AttendanceReader::class)->of([$here, $brought]);
        $this->assertNull($answers[$brought->id]->attendance, 'A brought registration not checked in is no no-show.');
        $this->assertSame(Attendance::NoShow, $answers[$here->id]->attendance, 'One made here follows the rule every registration has.');
    }

    /**
     * Bring a person's registration for a session, as an import run brings it.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who is registered.
     */
    private function bring(Session $session, Person $person): Registration
    {
        $brought = $this->app->make(Registrations::class)->bring($session, $person, 0);
        $this->assertNotInstanceOf(Refusal::class, $brought);

        return $brought;
    }

    /**
     * Do something as an import run does it.
     *
     * @param  \Closure(): void  $work  What is done.
     */
    private function asImport(\Closure $work): void
    {
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'importRun:sample');
        $this->actors->actingAs($import, static function () use ($work): bool {
            $work();

            return true;
        });
    }
}
