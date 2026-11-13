<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\PersonMerger;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A merge moves the roles a person holds, and who gave them, to the person kept (docs/design.md MEM-14):
 * nothing is left naming the merged person, and a role both held now is held once.
 */
final class RolesMergeTest extends PermissionsTestCase
{
    public function test_holdings_and_givers_move_to_the_person_kept_and_a_role_both_hold_is_held_once(): void
    {
        $kept = $this->person();
        $merged = $this->person();
        $both = $this->role(['events' => 'view']);
        $onlyMerged = $this->role(['events' => 'work']);
        $keptHolding = $this->give($kept, $both);
        $duplicate = $this->give($merged, $both);
        $moving = $this->give($merged, $onlyMerged);
        $given = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($this->person(), $this->role(), null, $merged));
        $this->assertInstanceOf(RoleGrant::class, $given);

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Person::class, $result);
        $this->assertSame(0, DB::table('role_grants')->where('person_id', $merged->id)->orWhere('given_by_person_id', $merged->id)->count());
        $this->assertNull($this->stored(RoleGrant::class)->find($duplicate->id));
        $this->assertSame($kept->id, $moving->fresh()?->person_id);
        $this->assertSame($kept->id, $keptHolding->fresh()?->person_id);
        $this->assertSame($kept->id, $given->fresh()?->given_by_person_id);
        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_kind', 'roleGrant')->where('record_public_id', $duplicate->public_id)->orderBy('sequence')->pluck('action')->all());
    }
}
