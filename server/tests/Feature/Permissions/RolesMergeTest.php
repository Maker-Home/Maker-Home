<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GrantType;
use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\GrantUses;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\RecordingHookAnnouncer;

/**
 * A merge moves the roles a person holds, and who gave them, to the person kept (docs/design.md MEM-14):
 * nothing is left naming the merged person, and a role both held now is held once. A holding the kept
 * person is given by the merge is announced as a role given; one folded into theirs is not.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RolesMergeTest extends PermissionsTestCase
{
    public function test_holdings_and_givers_move_to_the_person_kept_and_a_role_both_hold_is_held_once(): void
    {
        $kept = $this->person();
        $merged = $this->limitedAdmin();
        $both = $this->role([Permission::EventsSessionView]);
        $onlyMerged = $this->role([Permission::EventsSessionView, Permission::EventsSessionEdit]);
        $keptHolding = $this->grantRoleTo($kept, $both);
        $duplicate = $this->grantRoleTo($merged, $both);
        $moving = $this->grantRoleTo($merged, $onlyMerged);
        $given = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($this->person(), $this->role(), null, ActedBy::person($merged)));
        $this->assertInstanceOf(RoleGrant::class, $given);

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Person::class, $result);
        $this->assertSame(0, DB::table('role_grants')->where('person_id', $merged->id)->orWhere('granted_by_person_id', $merged->id)->count());
        $this->assertNull($this->stored(RoleGrant::class)->find($duplicate->id));
        $this->assertSame($kept->id, $moving->fresh()?->person_id);
        $this->assertSame($kept->id, $keptHolding->fresh()?->person_id);
        $this->assertSame($kept->id, $given->fresh()?->granted_by_person_id);
        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $duplicate->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    #[Group('slow')]
    public function test_a_merge_keeps_the_later_end_of_a_role_both_hold_and_never_loses_the_last_lasting_system_admin(): void
    {
        $merged = $this->admin();
        $this->withOnlyAdmin($merged, function () use ($merged): void {
            $kept = $this->limitedAdmin();
            $keptHolding = $this->stored(RoleGrant::class)->where('person_id', $kept->id)->firstOrFail();
            $mergedHolding = $this->stored(RoleGrant::class)->where('person_id', $merged->id)->where('role_id', $keptHolding->role_id)->whereNull('ends_at')->firstOrFail();
            $uses = $this->app->make(GrantUses::class);
            // A stamp asked inside a transaction is written once it commits, and this one is rolled back, so the
            // stamps of earlier calls are written as those calls left them.
            $mergedUse = CarbonImmutable::now()->startOfSecond();
            $this->stampedAt($keptHolding, $mergedUse->subHours(2));
            $this->stampedAt($mergedHolding, $mergedUse);

            $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

            $this->assertInstanceOf(Person::class, $result);
            $this->assertNull($keptHolding->fresh()?->ends_at, 'The kept holding takes the later end, which is none.');
            $this->assertNull($this->stored(RoleGrant::class)->find($mergedHolding->id));
            $this->assertSame([$kept->id], $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
            $this->assertEquals($mergedUse, $uses->lastUsedAt(GrantType::RoleGrant, [$keptHolding->id])[$keptHolding->id] ?? null, 'The later stamp of use is kept.');
        });
    }

    public function test_each_holding_a_merge_gives_the_person_kept_is_announced_and_a_folded_one_is_not(): void
    {
        $kept = $this->person();
        $merged = $this->limitedAdmin();
        $both = $this->role([Permission::EventsSessionView]);
        $onlyMerged = $this->role([Permission::EventsSessionView, Permission::EventsSessionEdit]);
        $this->grantRoleTo($kept, $both);
        $duplicate = $this->grantRoleTo($merged, $both);
        $moving = $this->grantRoleTo($merged, $onlyMerged);
        $endedHolding = $this->grantRoleTo($merged, $this->role());
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($endedHolding, ActedBy::person($this->admin()))));
        $before = count($this->grantedTo($kept));

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Person::class, $result);
        $granted = array_column(array_slice($this->grantedTo($kept), $before), 'roleId', 'roleGrantId');
        $this->assertCount(2, $granted, 'The two holdings that counted and moved, the admin role until tomorrow and the one only the merged person held.');
        $this->assertSame($onlyMerged->public_id, $granted[$moving->public_id] ?? null);
        $this->assertArrayNotHasKey($duplicate->public_id, $granted, 'A holding folded into the kept one is not announced.');
        $this->assertArrayNotHasKey($endedHolding->public_id, $granted, 'A holding that had ended is not announced.');
    }

    #[Group('slow')]
    public function test_a_merge_that_makes_the_person_kept_a_system_admin_announces_that_it_carries_the_global_admin_permission(): void
    {
        $merged = $this->admin();
        $this->withOnlyAdmin($merged, function () use ($merged): void {
            $kept = $this->person();

            $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

            $this->assertInstanceOf(Person::class, $result);
            $granted = $this->grantedTo($kept);
            $this->assertNotSame([], $granted);
            $this->assertContains(true, array_column($granted, 'carriesGlobalAdmin'));
        });
    }

    /**
     * What each `role.granted` announced for a person was about, in order.
     *
     * @param  Person  $person  The person.
     * @return list<array<string, string|int|bool|null>>
     */
    private function grantedTo(Person $person): array
    {
        $recorder = $this->app->make(HookAnnouncer::class);
        $this->assertInstanceOf(RecordingHookAnnouncer::class, $recorder);
        $granted = [];
        foreach ($recorder->announced as [$hook, $about]) {
            if ($hook === HookName::RoleGranted && $about['personId'] === $person->public_id) {
                $granted[] = $about;
            }
        }

        return $granted;
    }

    /**
     * Stamp a role given as used at a moment, as an earlier call left it.
     *
     * @param  RoleGrant  $grant  The holding.
     * @param  CarbonImmutable  $at  When.
     */
    private function stampedAt(RoleGrant $grant, CarbonImmutable $at): void
    {
        $this->app->make(WorkingStore::class)->statement(
            WorkingTable::RoleGrantUses,
            'INSERT INTO role_grant_uses (role_grant_id, last_used_at) VALUES (?, ?::timestamptz) '
            .'ON CONFLICT (role_grant_id) DO UPDATE SET last_used_at = EXCLUDED.last_used_at',
            [$grant->id, $at->utc()->format('Y-m-d H:i:s.uP')],
        );
    }
}
