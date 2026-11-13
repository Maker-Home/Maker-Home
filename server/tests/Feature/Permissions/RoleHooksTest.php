<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Jobs\Permissions\AnnounceEndedRoles;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleAnnouncements;
use App\Services\Permissions\RoleGrantService;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\RecordingHookAnnouncer;

/**
 * A role given and a holding ended are announced (docs/design.md PRM-7, D127, section 6.3): `role.granted`
 * and `role.ended` in the change's own transaction, naming the person, the role, the holding and whether
 * the role carries the global admin permission; a holding that reaches its end date by the daily job,
 * once.
 */
final class RoleHooksTest extends PermissionsTestCase
{
    public function test_giving_a_role_announces_it_with_who_what_and_whether_it_makes_a_system_admin(): void
    {
        $admin = $this->limitedAdmin();
        $person = $this->person();
        $role = $this->role(['events' => 'view']);
        $endsAt = CarbonImmutable::now()->addWeek()->startOfSecond();

        $grant = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, $endsAt, $admin));
        $this->assertInstanceOf(RoleGrant::class, $grant);
        $again = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, $endsAt, $admin));
        $this->assertInstanceOf(RoleGrant::class, $again);
        $madeAdmin = $this->admin();

        $granted = $this->announced(HookName::RoleGranted);
        $this->assertContains([
            'personId' => $person->public_id,
            'roleId' => $role->public_id,
            'givenRoleId' => $grant->public_id,
            'carriesGlobalAdmin' => false,
            'endsAt' => $endsAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ], $granted);
        $this->assertCount(1, array_filter($granted, static fn (array $about): bool => $about['givenRoleId'] === $grant->public_id), 'A role held already is not announced again.');
        $toAdmin = array_values(array_filter($granted, static fn (array $about): bool => $about['personId'] === $madeAdmin->public_id));
        $this->assertCount(1, $toAdmin);
        $this->assertTrue($toAdmin[0]['carriesGlobalAdmin']);
    }

    public function test_a_refused_give_announces_nothing(): void
    {
        $admin = $this->limitedAdmin();
        $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($admin, $this->role(), null, $admin));

        $this->assertSame([], array_filter($this->announced(HookName::RoleGranted), static fn (array $about): bool => $about['personId'] === $admin->public_id && $about['carriesGlobalAdmin'] === false));
    }

    public function test_ending_a_holding_announces_it_once_and_the_job_does_not_announce_it_again(): void
    {
        $admin = $this->limitedAdmin();
        $person = $this->person();
        $role = $this->role();
        $grant = $this->give($person, $role);

        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($grant, $admin)));
        $this->app->make(RoleAnnouncements::class)->announceReachedEnds();

        $ended = array_values(array_filter($this->announced(HookName::RoleEnded), static fn (array $about): bool => $about['givenRoleId'] === $grant->public_id));
        $this->assertCount(1, $ended);
        $this->assertSame($person->public_id, $ended[0]['personId']);
        $this->assertSame($role->public_id, $ended[0]['roleId']);
        $this->assertFalse($ended[0]['carriesGlobalAdmin']);
        $this->assertSame(1, DB::table('role_end_announcements')->where('role_grant_id', $grant->id)->count());
    }

    public function test_the_daily_job_announces_a_holding_that_reached_its_end_once(): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $person = $this->person();
        $grant = $this->give($person, $this->role(), $now->addHour());
        $lasting = $this->give($this->person(), $this->role(), $now->addDays(3));
        $announcements = $this->app->make(RoleAnnouncements::class);

        $announcements->announceReachedEnds();
        $this->assertSame([], $this->endedOf($grant), 'A holding is announced only once it has reached its end.');

        $this->travelTo($now->addHours(2));
        $this->app->call([new AnnounceEndedRoles, 'handle']);
        $this->app->call([new AnnounceEndedRoles, 'handle']);

        $this->assertCount(1, $this->endedOf($grant));
        $this->assertSame($person->public_id, $this->endedOf($grant)[0]['personId']);
        $this->assertSame([], $this->endedOf($lasting));
    }

    public function test_the_job_looks_back_a_week_and_no_further(): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $recent = $this->give($this->person(), $this->role(), $now->addDay());
        $old = $this->give($this->person(), $this->role(), $now->addMinute());

        $this->travelTo($now->addMinute()->addDays(RoleAnnouncements::LOOK_BACK_DAYS)->addHour());
        $this->app->make(RoleAnnouncements::class)->announceReachedEnds();

        $this->assertCount(1, $this->endedOf($recent));
        $this->assertSame([], $this->endedOf($old));
    }

    public function test_the_job_is_scheduled_daily_and_may_be_scheduled_by_a_person(): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (object $event): bool => ($event->description ?? null) === AnnounceEndedRoles::key()));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame([], AnnounceEndedRoles::parameters());
    }

    /**
     * What each announcement of a hook was about, in order.
     *
     * @param  HookName  $hook  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    private function announced(HookName $hook): array
    {
        $recorder = $this->app->make(HookAnnouncer::class);
        $this->assertInstanceOf(RecordingHookAnnouncer::class, $recorder);

        return array_values(array_map(static fn (array $announced): array => $announced[1], array_filter($recorder->announced, static fn (array $announced): bool => $announced[0] === $hook)));
    }

    /**
     * The announcements that a holding ended.
     *
     * @param  RoleGrant  $grant  The holding.
     * @return list<array<string, string|int|bool|null>>
     */
    private function endedOf(RoleGrant $grant): array
    {
        return array_values(array_filter($this->announced(HookName::RoleEnded), static fn (array $about): bool => $about['givenRoleId'] === $grant->public_id));
    }
}
