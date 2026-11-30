<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Memberships\MembershipDays;
use App\Support\Referrals\ReferralSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * listPersonReferrals, listReferrals and readReferral, and what a person's record and the organization's
 * read say of referrals (docs/design.md REF-1, REF-4, SEC-10): a member lists the referrals they made, the
 * newest first, and is never told who joined, why one earned nothing, the day one qualifies or the reward,
 * nor when one was settled, which an admin who views every referral is shown; every referral is listed and read with that
 * permission, kept to a member, a new member or some statuses; a person's record carries their code, the
 * counts of their referrals and, to that admin, the referral they joined by; and the list of people reads
 * no more however many referrals its people made.
 */
final class ReferralListsTest extends MembershipsTestCase
{
    /** What an admin who reads referrals holds: a role that carries the permission to refer gives it for every person. */
    private const array ADMIN = [Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonReferralView, Permission::MembersReferralCodeEdit];

    public function test_a_member_lists_their_referrals_newest_first_naming_who_joined_and_only_an_admin_is_told_the_rest(): void
    {
        $member = $this->member();
        [$first, $second] = [$this->referral($member), $this->referral($member)];
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn(self::ADMIN);

        $listed = $this->callOperation('GET', $this->personPath($member), null, $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame([$second->public_id, $first->public_id], array_column((array) $listed->json('items'), 'id'));
        $listed->assertJsonPath('items.0.status', 'pending')->assertJsonPath('items.0.referrer.id', $member->public_id)
            ->assertJsonPath('items.0.code', $second->code)->assertJsonPath('items.0.joinedOn', $this->app->make(MembershipDays::class)->today());
        foreach (['detail', 'qualifiesOn', 'settledAt', 'reward'] as $hidden) {
            $listed->assertJsonMissingPath('items.0.'.$hidden);
        }
        $listed->assertJsonPath('items.0.referred.id', $this->stored(Person::class)->whereKey($second->referred_person_id)->value('public_id'));
        $this->callOperation('GET', $this->personPath($member), null, $admin)->assertStatus(200)
            ->assertJsonPath('items.0.referred.id', $this->stored(Person::class)->whereKey($second->referred_person_id)->value('public_id'))
            ->assertJsonPath('items.0.detail', null)->assertJsonPath('items.0.qualifiesOn', null)->assertJsonPath('items.0.settledAt', null)->assertJsonPath('items.0.reward', null);
    }

    public function test_a_persons_list_is_paged_and_kept_to_some_statuses(): void
    {
        $member = $this->member();
        $made = [$this->referral($member), $this->referral($member), $this->referral($member)];
        [, $as] = $this->signedIn(person: $member);

        $this->assertSame(array_reverse(array_map(static fn (Referral $one): string => $one->public_id, $made)), $this->everyPage($this->personPath($member).'?limit=1', $as));
        $this->assertCount(3, $this->everyPage($this->personPath($member).'?status=pending,rewarded', $as));
        $this->assertSame([], $this->everyPage($this->personPath($member).'?status=noReward', $as));
        $this->callOperation('GET', $this->personPath($member).'?status=kept', null, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_every_referral_is_listed_and_read_with_the_permission_to_view_referrals_kept_to_a_referrer_or_a_person_referred(): void
    {
        $member = $this->member();
        $other = $this->member();
        [$first, $second] = [$this->referral($member), $this->referral($member)];
        $elsewhere = $this->referral($other);
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $asMember] = $this->signedIn(person: $member);
        $referred = $this->stored(Person::class)->whereKey($elsewhere->referred_person_id)->sole();

        $this->assertSame([$second->public_id, $first->public_id], $this->everyPage('/api/v1/referrals?limit=1&referrerId='.$member->public_id, $admin));
        $this->assertSame([$elsewhere->public_id], $this->everyPage('/api/v1/referrals?referredId='.$referred->public_id, $admin));
        $this->assertSame([], $this->everyPage('/api/v1/referrals?referrerId='.$this->unknownId()->value, $admin), 'An id that names nobody lists nothing.');
        $this->callOperation('GET', '/api/v1/referrals/'.$elsewhere->public_id, null, $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $elsewhere->public_id)->assertJsonPath('referrer.id', $other->public_id)->assertJsonPath('referred.id', $referred->public_id)
            ->assertJsonPath('status', 'pending')->assertJsonPath('reward', null);
        $this->callOperation('GET', '/api/v1/referrals/'.$this->unknownId()->value, null, $admin)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/referrals', null, $asMember)->assertStatus(403)->assertJsonPath('error.permission', 'members.referral.view');
        $this->callOperation('GET', '/api/v1/referrals/'.$first->public_id, null, $asMember)->assertStatus(403);
    }

    public function test_a_persons_record_carries_their_code_and_counts_and_to_an_admin_the_referral_they_joined_by(): void
    {
        $member = $this->member();
        $this->settings->set(ReferralSettings::ON, true);
        [, $as] = $this->signedIn(person: $member);
        $code = (string) $this->callOperation('PUT', '/api/v1/people/'.$member->public_id.'/referralCode', null, $as)->assertStatus(200)->json('code');
        $made = $this->referral($member);
        $joiner = $this->stored(Person::class)->whereKey($made->referred_person_id)->sole();
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $asJoiner] = $this->signedIn(person: $joiner);

        $this->callOperation('GET', '/api/v1/people/'.$member->public_id, null, $as)->assertStatus(200)
            ->assertJsonPath('referralCode', $code)->assertJsonPath('referrals', ['pending' => 1, 'rewarded' => 0, 'noReward' => 0])
            ->assertJsonMissingPath('referredBy');
        $this->callOperation('GET', '/api/v1/people/'.$joiner->public_id, null, $asJoiner)->assertStatus(200)
            ->assertJsonPath('referralCode', null)->assertJsonMissingPath('referredBy');
        $this->callOperation('GET', '/api/v1/people/'.$joiner->public_id, null, $admin)->assertStatus(200)
            ->assertJsonPath('referredBy.referralId', $made->public_id)->assertJsonPath('referredBy.referrer.id', $member->public_id)
            ->assertJsonPath('referredBy.status', 'pending');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id, null, $admin)->assertJsonPath('referredBy', null);
    }

    public function test_the_organizations_read_says_whether_referrals_are_offered(): void
    {
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('referralsOn', false);
        $this->settings->set(ReferralSettings::ON, true);
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('referralsOn', true);
    }

    public function test_the_statements_of_a_page_of_people_and_of_a_persons_referrals_do_not_grow_with_referrals(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $token = 'Referrer'.bin2hex(random_bytes(5));
        [$member, $another] = [$this->member($token), $this->member($token)];
        $this->referral($member);
        $people = fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?limit=20&search='.$token, null, $admin)->assertStatus(200)->assertJsonCount(2, 'items');
        $theirs = fn (): TestResponse => $this->callOperation('GET', $this->personPath($member), null, $admin)->assertStatus(200);
        $people();
        $theirs();
        $onePage = $this->statementsOf($people);
        $oneList = $this->statementsOf($theirs);
        foreach (range(1, 3) as $more) {
            $this->referral($member);
            $this->referral($another);
        }

        $this->assertSame($onePage, $this->statementsOf($people), 'More referrals cost a page of people nothing more.');
        $this->assertSame($oneList, $this->statementsOf($theirs), 'Four referrals cost what one does.');
        $counts = array_column((array) $people()->json('items'), 'referrals', 'id');
        $this->assertSame([4, 3], [$counts[$member->public_id]['pending'] ?? null, $counts[$another->public_id]['pending'] ?? null], 'A row carries the counts of its person.');
    }

    /**
     * A new person in good standing.
     *
     * @param  ?string  $name  Words their name holds, where a test finds them by it; none for a name of the fixture's own.
     */
    private function member(?string $name = null): Person
    {
        $holder = $name === null ? null : $this->people->person(name: 'Sample Person '.$name);

        return $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding(holder: $holder)->person_id)->sole();
    }

    /**
     * A referral by a member of a new person who joined, written as placing writes one.
     *
     * @param  Person  $referrer  The member.
     */
    private function referral(Person $referrer): Referral
    {
        $membership = $this->fixture->inGoodStanding();
        $referral = new Referral(['referrer_person_id' => $referrer->id, 'referred_person_id' => $membership->person_id, 'membership_id' => $membership->id, 'code' => 'AB'.strtoupper(bin2hex(random_bytes(3)))]);
        DB::transaction(static fn (): bool => $referral->save());

        return $referral;
    }

    /**
     * The path of a person's referrals.
     *
     * @param  Person  $person  The person.
     */
    private function personPath(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/referrals';
    }

    /**
     * The ids of every row of a list, reading every page.
     *
     * @param  string  $path  The list's path, with its query.
     * @param  array<string, string>  $headers  The caller.
     * @return list<string>
     */
    private function everyPage(string $path, array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $path.($cursor === null ? '' : (str_contains($path, '?') ? '&' : '?').'cursor='.rawurlencode($cursor)), null, $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $ids[] = (string) $item['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $ids;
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
