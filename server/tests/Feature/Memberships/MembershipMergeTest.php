<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PersonMerger;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use Illuminate\Support\Facades\DB;

/**
 * A merge of two people moves their memberships to the person kept, each row once through its audit
 * path, and both histories stay (docs/design.md MEM-14).
 */
final class MembershipMergeTest extends MembershipsTestCase
{
    public function test_a_merge_moves_every_membership_reference_to_the_person_kept_and_keeps_both_histories(): void
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptOwn = $this->fixture->lapsed();
        $keptOwn = $this->move($keptOwn, $kept);
        $held = $this->fixture->inGoodStanding(holder: $merged);
        $paidFor = $memberships->create(new NewMembership($this->people->person(), $this->fixture->plan(), payer: $merged));
        $this->assertInstanceOf(Membership::class, $paidFor);
        $assigned = $memberships->assign($this->people->person(), $this->fixture->plan(), 'Given by the merged person.', null, ActedBy::person($merged));
        $this->assertInstanceOf(Membership::class, $assigned);
        $sequence = (int) DB::table('audit_entries')->max('sequence');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, $this->reread($held)->person_id);
        $this->assertSame($kept->id, $this->reread($paidFor)->payer_person_id);
        $this->assertSame($kept->id, $this->reread($assigned)->assigned_by_person_id);
        foreach (['memberships' => ['person_id', 'payer_person_id', 'assigned_by_person_id']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame(0, DB::table($table)->where($column, $merged->id)->count(), "{$table}.{$column}");
            }
        }
        foreach ([[$held->public_id, 'membership'], [$paidFor->public_id, 'membership'], [$assigned->public_id, 'membership']] as [$publicId, $type]) {
            $this->assertSame(1, DB::table('audit_entries')->where('sequence', '>', $sequence)->where('record_type', $type)->where('record_public_id', $publicId)->where('action', 'updated')->count());
        }
        $this->assertSame(2, $this->stored(Membership::class)->where('person_id', $kept->id)->count(), 'Both people\'s memberships stay.');
        $this->assertSame($keptOwn->id, $this->stored(Membership::class)->where('person_id', $kept->id)->orderBy('id')->firstOrFail()->id);
        $status = $this->app->make(MembershipStatuses::class)->getStatusNow($kept);
        $this->assertSame(MembershipStatus::Good, $status->status);
        $this->assertSame($held->id, $status->membership?->id);
    }

    /**
     * Give a membership to another person by a merge of its holder into them, as the merge does.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $to  Who holds it after.
     */
    private function move(Membership $membership, Person $to): Membership
    {
        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($to, $holder));

        return $this->reread($membership);
    }

    /**
     * A membership read again.
     *
     * @param  Membership  $membership  The membership.
     */
    private function reread(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->firstOrFail();
    }
}
