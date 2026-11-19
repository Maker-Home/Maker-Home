<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Permissions\RoleGrant;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Permissions\RoleGrantService;
use Carbon\CarbonImmutable;

/**
 * Where a signature request stands (docs/design.md AGR-6), worked out each time and never stored: each
 * cause of `ended` ends it, so nobody signs through it. Its maker taken off the class or suspended, or an
 * admin's role ended; a signature given another way; the class's attendance submitted, or the class
 * canceled; and the clock.
 */
final class SignatureRequestStatusTest extends SignatureRequestsTestCase
{
    public function test_its_maker_taken_off_the_class_or_suspended_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($at['event'], [$this->people->withSignIn()]));
        $this->assertSame('ended', $this->statusOf($made), 'Taken off the class.');

        $suspended = $this->arrivedWaiting();
        $code = $this->press($suspended['checkInId'], $suspended['as'])->assertStatus(201);
        $this->app->make(Suspensions::class)->suspend($suspended['teacher'], 'For the test.', $this->people->withSignIn());
        $this->assertSame('ended', $this->statusOf($code), 'Suspended.');
        $this->assertSame('signatureRequestRefused', $this->sign($code)->json('error.code'));
    }

    public function test_an_admins_role_ended_ends_theirs(): void
    {
        $at = $this->arrivedWaiting();
        [$admin, $as] = $this->signedIn([Permission::EventsAttendanceTake, Permission::EventsRosterView, Permission::MembersPersonView]);
        $made = $this->press($at['checkInId'], $as)->assertStatus(201);
        $this->assertSame('open', $this->statusOf($made));

        foreach ($this->stored(RoleGrant::class)->where('person_id', $admin->id)->get() as $grant) {
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->changeEnd($grant, CarbonImmutable::now()->subSecond(), null));
        }
        $this->assertSame('ended', $this->statusOf($made));
    }

    public function test_a_signature_given_another_way_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $this->signWaiver($at['person']);

        $this->assertSame('ended', $this->statusOf($made), 'Current in the waiver, before the check-in follows.');
        $this->deliverSignatureHooks($at['person']);
        $this->assertSame('ended', $this->statusOf($made), 'Checked in.');
    }

    public function test_attendance_submitted_or_the_class_canceled_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->callOperation('POST', '/api/v1/events/'.$at['event']->public_id.'/attendanceSubmission', headers: $at['as'])->assertStatus(200);
        $this->assertSame('ended', $this->statusOf($made), 'Submitted.');

        $canceled = $this->arrivedWaiting();
        [, $admin] = $this->signedIn([Permission::EventsAttendanceTake, Permission::EventsRosterView, Permission::MembersPersonView]);
        $code = $this->press($canceled['checkInId'], $admin)->assertStatus(201);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($canceled['event']->id)->sole(), 'The room flooded.'));
        $this->assertSame('ended', $this->statusOf($code), 'Canceled.');
    }

    public function test_the_clock_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addSeconds(599));
        $this->assertSame('open', $this->statusOf($made));
        $this->travelTo(CarbonImmutable::now()->addSeconds(2));
        $this->assertSame('ended', $this->statusOf($made));
        $this->assertSame('This no longer works. Ask your instructor for a new code.', $this->sign($made)->assertStatus(422)->assertJsonPath('error.code', 'signatureRequestRefused')->json('error.message'));
    }
}
