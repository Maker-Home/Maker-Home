<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Jobs\Permissions\AnnounceEndedRoles;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleAnnouncements;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\RecordingHookAnnouncer;

/**
 * A role given and a holding ended are announced (PRM-7, D127, `docs/reference/pluginsAndHooks.md`): `role.granted`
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
        $role = $this->role([Permission::EventsSessionView]);
        $endsAt = CarbonImmutable::now()->addWeek()->startOfSecond();

        $grant = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $role, $endsAt, ActedBy::person($admin)));
        $this->assertInstanceOf(RoleGrant::class, $grant);
        $again = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $role, $endsAt, ActedBy::person($admin)));
        $this->assertInstanceOf(RoleGrant::class, $again);
        $madeAdmin = $this->admin();

        $granted = $this->announced(HookName::RoleGranted);
        $this->assertContains([
            'personId' => $person->public_id,
            'roleId' => $role->public_id,
            'roleGrantId' => $grant->public_id,
            'carriesGlobalAdmin' => false,
            'endsAt' => $endsAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ], $granted);
        $this->assertCount(1, array_filter($granted, static fn (array $about): bool => $about['roleGrantId'] === $grant->public_id), 'A role held already is not announced again.');
        $toAdmin = array_values(array_filter($granted, static fn (array $about): bool => $about['personId'] === $madeAdmin->public_id));
        $this->assertCount(1, $toAdmin);
        $this->assertTrue($toAdmin[0]['carriesGlobalAdmin']);
    }

    public function test_a_refused_give_announces_nothing(): void
    {
        $admin = $this->limitedAdmin();
        $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($admin, $this->role(), null, ActedBy::person($admin)));

        $this->assertSame([], array_filter($this->announced(HookName::RoleGranted), static fn (array $about): bool => $about['personId'] === $admin->public_id && $about['carriesGlobalAdmin'] === false));
    }

    public function test_ending_a_holding_announces_it_once_and_the_job_does_not_announce_it_again(): void
    {
        $admin = $this->limitedAdmin();
        $person = $this->person();
        $role = $this->role();
        $grant = $this->grantRoleTo($person, $role);

        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::person($admin))));
        $this->app->make(RoleAnnouncements::class)->announceReachedEnds();

        $ended = array_values(array_filter($this->announced(HookName::RoleEnded), static fn (array $about): bool => $about['roleGrantId'] === $grant->public_id));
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
        $grant = $this->grantRoleTo($person, $this->role(), $now->addHour());
        $lasting = $this->grantRoleTo($this->person(), $this->role(), $now->addDays(3));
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

    public function test_the_job_announces_an_end_reached_long_ago_that_no_run_announced(): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $longAgo = $this->grantRoleTo($this->person(), $this->role(), $now->addMinute());

        $this->travelTo($now->addDays(40));
        $this->app->make(RoleAnnouncements::class)->announceReachedEnds();
        $this->app->make(RoleAnnouncements::class)->announceReachedEnds();

        $this->assertCount(1, $this->endedOf($longAgo), 'An end the job did not run for is announced late, and once.');
    }

    public function test_changing_an_end_to_now_or_before_ends_the_holding_now_and_announces_it_once(): void
    {
        $admin = $this->limitedAdmin();
        $now = CarbonImmutable::now()->startOfSecond();
        $this->travelTo($now);
        $grant = $this->grantRoleTo($this->person(), $this->role(), $now->addWeek());
        $grants = $this->app->make(RoleGrantService::class);

        $changed = $this->asSomeone(fn (): RoleGrant|Refusal => $grants->changeEnd($grant, $now->subDays(10)->toDateTimeImmutable(), ActedBy::person($admin)));
        $this->app->make(RoleAnnouncements::class)->announceReachedEnds();

        $this->assertInstanceOf(RoleGrant::class, $changed);
        $this->assertTrue($changed->ends_at?->equalTo($now), 'A past end ends the holding now, never in the past.');
        $this->assertCount(1, $this->endedOf($grant));
        $this->assertSame($now->utc()->format('Y-m-d\TH:i:s.u\Z'), $this->endedOf($grant)[0]['endedAt']);
    }

    public function test_a_role_given_with_an_end_at_or_before_now_is_refused_and_announces_nothing(): void
    {
        $person = $this->person();
        $now = CarbonImmutable::now()->startOfSecond();
        $this->travelTo($now);

        foreach ([$now, $now->subDay()] as $endsAt) {
            $refused = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $this->role(), $endsAt, ActedBy::system()));

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('invalidArgument', $refused->code->value);
        }
        $this->assertSame([], array_filter($this->announced(HookName::RoleGranted), static fn (array $about): bool => $about['personId'] === $person->public_id));
        $this->assertSame(0, DB::table('role_grants')->where('person_id', $person->id)->count());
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
        return array_values(array_filter($this->announced(HookName::RoleEnded), static fn (array $about): bool => $about['roleGrantId'] === $grant->public_id));
    }
}
