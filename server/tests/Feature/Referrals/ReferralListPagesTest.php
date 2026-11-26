<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Enums\Catalogue\Permission;
use App\Enums\Referrals\ReferralSettlement;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Memberships\MembershipDays;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * listPersonReferrals and listReferrals kept to statuses before their pages are cut (docs/design.md REF-4,
 * API-5): a settled referral by its stored settlement, and one not settled by where it stands now, asked
 * of every one before the page; each status gives full pages of exactly the referrals that stand so, the
 * newest first; a page costs the same statements however many referrals not settled there are; and a list
 * kept to pending and no reward together asks nothing of the referrals not settled, which stand one of the two.
 */
final class ReferralListPagesTest extends MembershipsTestCase
{
    /** What an admin who reads referrals holds. */
    private const array ADMIN = [Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonReferralView];

    public function test_each_status_gives_full_pages_of_exactly_the_referrals_that_stand_so_on_both_lists(): void
    {
        $member = $this->member();
        $made = [];
        foreach (range(1, 2) as $round) {
            $made['pending'][] = $this->referral($member, $this->fixture->inGoodStanding());
            $made['lapsed'][] = $this->referral($member, $this->fixture->lapsed());
            $made['rewarded'][] = $this->referral($member, $this->fixture->inGoodStanding(), ReferralSettlement::Rewarded);
            $made['samePlan'][] = $this->referral($member, $this->fixture->inGoodStanding(), ReferralSettlement::SamePlan);
        }
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn(self::ADMIN);
        $newestFirst = static function (Referral ...$referrals): array {
            usort($referrals, static fn (Referral $one, Referral $other): int => $other->id <=> $one->id);

            return array_map(static fn (Referral $referral): string => $referral->public_id, $referrals);
        };
        $expected = [
            'pending' => $newestFirst(...$made['pending']),
            'rewarded' => $newestFirst(...$made['rewarded']),
            'noReward' => $newestFirst(...$made['lapsed'], ...$made['samePlan']),
            'pending,noReward' => $newestFirst(...$made['pending'], ...$made['lapsed'], ...$made['samePlan']),
            'rewarded,noReward' => $newestFirst(...$made['rewarded'], ...$made['lapsed'], ...$made['samePlan']),
        ];

        foreach ($expected as $statuses => $ids) {
            foreach (['/api/v1/people/'.$member->public_id.'/referrals?' => $as, '/api/v1/referrals?referrerId='.$member->public_id.'&' => $admin] as $path => $caller) {
                $pages = $this->pages($path.'status='.$statuses.'&limit=1', $caller);
                $this->assertSame(array_map(static fn (string $id): array => [$id], $ids), $pages, 'Kept to '.$statuses.': one referral a page, every page full, the newest first.');
            }
        }
        $this->callOperation('GET', '/api/v1/referrals/'.$made['lapsed'][0]->public_id, null, $admin)->assertStatus(200)->assertJsonPath('status', 'noReward')->assertJsonPath('settledAt', null);
    }

    public function test_a_page_kept_to_a_status_costs_the_same_statements_however_many_referrals_are_not_settled(): void
    {
        $member = $this->member();
        foreach (range(1, 2) as $made) {
            $this->referral($member, $this->fixture->inGoodStanding());
        }
        [, $as] = $this->signedIn(person: $member);
        $page = fn (): TestResponse => $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/referrals?status=pending&limit=1', null, $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $page();
        $few = $this->statementsOf($page);
        foreach (range(1, 4) as $made) {
            $this->referral($member, $this->fixture->inGoodStanding());
        }

        $this->assertSame($few, $this->statementsOf($page), 'Six referrals not settled cost a page what two do: where they stand is asked in one batch.');
    }

    public function test_a_list_kept_to_pending_and_no_reward_asks_nothing_of_the_referrals_not_settled(): void
    {
        $member = $this->member();
        foreach (range(1, 2) as $made) {
            $this->referral($member, $this->fixture->inGoodStanding());
            $this->referral($member, $this->fixture->lapsed());
        }
        $this->referral($member, $this->fixture->inGoodStanding(), ReferralSettlement::Rewarded);
        [, $as] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/referrals?limit=2';
        $every = fn (): TestResponse => $this->callOperation('GET', $path, null, $as)->assertStatus(200)->assertJsonCount(2, 'items');
        $kept = fn (): TestResponse => $this->callOperation('GET', $path.'&status=pending,noReward', null, $as)->assertStatus(200)->assertJsonCount(2, 'items');
        $every();
        $kept();

        $this->assertSame($this->statementsOf($every), $this->statementsOf($kept), 'One not settled is pending or earned nothing: where both are asked, where each stands is not asked before the page.');
    }

    /**
     * A new person in good standing.
     */
    private function member(): Person
    {
        return $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole();
    }

    /**
     * A referral by a member of the holder of a membership, written as placing writes one, and settled
     * where a settlement is given, as the daily job settles one.
     *
     * @param  Person  $referrer  The member.
     * @param  Membership  $membership  The membership it is for.
     * @param  ?ReferralSettlement  $settlement  How it was settled; null for one not settled.
     */
    private function referral(Person $referrer, Membership $membership, ?ReferralSettlement $settlement = null): Referral
    {
        $referral = new Referral([
            'referrer_person_id' => $referrer->id,
            'referred_person_id' => $membership->person_id,
            'membership_id' => $membership->id,
            'code' => 'AB'.strtoupper(bin2hex(random_bytes(3))),
            'settlement' => $settlement,
            'settled_at' => $settlement === null ? null : $this->app->make(MembershipDays::class)->now(),
        ]);
        DB::transaction(static fn (): bool => $referral->save());

        return $referral;
    }

    /**
     * Every page of a list, each as the ids of its items, read by following its cursor.
     *
     * @param  string  $path  The list's path, with its query.
     * @param  array<string, string>  $headers  The caller.
     * @return list<list<string>>
     */
    private function pages(string $path, array $headers): array
    {
        $pages = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $path.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), null, $headers)->assertStatus(200);
            $pages[] = array_values(array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', (array) $page->json('items')));
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $pages;
    }

    /**
     * How many statements a call runs.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }
}
