<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Sessions\AgeLine;
use App\Services\Registrations\Registrations;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use Carbon\CarbonImmutable;

/**
 * An age line is a limit no role lifts (docs/design.md PRM-10, D295): a system admin, who holds every
 * permission, is still refused a session their age keeps them from, and registers nobody else past it.
 */
final class AgeLineGlobalAdminTest extends RegistrationsTestCase
{
    public function test_a_system_admin_too_young_for_an_event_is_refused_and_registers_nobody_too_young_for_it(): void
    {
        $start = $this->at(10);
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll]], $start);
        $day = CarbonImmutable::instance($start)->startOfDay();
        $youngAdmin = $this->bornOn($day->subYears(15)->toDateTimeImmutable());
        $this->app->make(SystemAdmins::class)->grant($youngAdmin);
        $admin = $this->bornOn($day->subYears(40)->toDateTimeImmutable());
        $this->app->make(SystemAdmins::class)->grant($admin);
        $tooYoung = $this->bornOn($day->subYears(15)->toDateTimeImmutable());

        $own = $this->registrations->attempt($session, $youngAdmin);
        $byAdmin = $this->app->make(Registrations::class)->register(new RegistrationAsk($session, $tooYoung, [], $admin, adminReason: 'Past the line.', withoutCharge: true));

        $this->assertInstanceOf(Refusal::class, $own);
        $this->assertSame('ageLineExcludes', $own->code->value);
        $this->assertInstanceOf(Refusal::class, $byAdmin);
        $this->assertSame('ageLineExcludes', $byAdmin->code->value);
    }
}
