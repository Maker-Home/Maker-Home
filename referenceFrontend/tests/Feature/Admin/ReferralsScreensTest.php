<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\MembershipWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's list of referrals (docs/design.md REF-1 to REF-4), with the client faked: each row with the
 * member who referred and the person who joined, each leading to their page, the day joined, the status,
 * each detail, the day it qualifies and each reward; the list's bar (ADM-1) with Status, Referrer and
 * Referred person, sent to the API and redrawn in place; the pages; and the menu's entry in the People group, drawn disabled for a
 * person who may not list every membership.
 */
final class ReferralsScreensTest extends AdminScreenTestCase
{
    /** The permission that lists every referral. */
    private const array LIST = ['members.referral.view'];

    /**
     * A referral as an admin reads it.
     *
     * @param  string  $word  A word its id and the referred person's are made from.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function referral(string $word, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"r00000000000000000000000000000000"', 'referrer' => A::personSummary('referrer', 'Sample Referrer'),
            'referred' => A::personSummary($word.'P', 'Joined '.ucfirst($word)), 'code' => 'K7M2Q9XR', 'joinedOn' => self::day('-10 days'), 'status' => 'noReward',
            'detail' => null, 'qualifiesOn' => null, 'settledAt' => null, 'reward' => null, ...$fields];
    }

    public function test_each_row_shows_both_people_the_day_the_status_each_detail_and_each_reward(): void
    {
        $this->signInHolding([...self::LIST, 'members.person.view']);
        $details = ['lapsed' => 'Lapsed', 'ended' => 'Ended', 'refunded' => 'Refunded', 'notCharged' => 'Nothing charged', 'samePlan' => 'Same household or plan',
            'referrerNotRenewing' => 'Referrer not renewing', 'referrerNotMember' => 'Referrer not a member'];
        $rows = [
            self::referral('pending', ['status' => 'pending', 'qualifiesOn' => self::day('+80 days')]),
            self::referral('months', ['status' => 'rewarded', 'settledAt' => A::MOMENT, 'reward' => ['type' => 'freeMonths', 'months' => 2, 'amount' => null, 'freeMonthGrantId' => A::id('grant'), 'membershipId' => A::id('membership'), 'creditId' => null]]),
            self::referral('credit', ['status' => 'rewarded', 'settledAt' => A::MOMENT, 'reward' => ['type' => 'credit', 'months' => null, 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'freeMonthGrantId' => null, 'membershipId' => null, 'creditId' => A::id('credit')]]),
        ];
        foreach (array_keys($details) as $detail) {
            $rows[] = self::referral($detail, ['detail' => $detail]);
        }
        $this->api->respond('GET', '/api/v1/referrals', 200, A::list($rows));

        $page = $this->get('/admin/referrals');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Referrals', 'Financials');
        $page->assertSeeInOrder(['Referrer', 'Referred', 'Joined', 'Status', 'Detail', 'Qualifies on', 'Reward',
            'Sample Referrer', 'Joined Pending', self::shownDay('-10 days'), 'Pending', self::shownDay('+80 days'),
            'Joined Months', 'Rewarded', '2 free months',
            'Joined Credit', 'Rewarded', '$25.00 credit',
            ...array_values($details)]);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('referrer').'"', false)->assertSee('href="http://localhost/admin/people/'.A::id('pendingP').'"', false);
        $page->assertSee('<a href="http://localhost/admin/memberships/'.A::id('membership').'">2 free months</a>', false)->assertDontSee('>$25.00 credit</a>', false);
        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/referrals')[0]['query']);
    }

    public function test_the_bar_draws_status_referrer_and_referred_person_and_sends_each_with_its_pages_in_place(): void
    {
        $this->signInHolding([...self::LIST]);
        $this->api->respond('GET', '/api/v1/referrals', 200, A::list([self::referral('pending', ['status' => 'pending'])], 'moreReferrals'));
        $this->api->respond('GET', '/api/v1/referrals', 200, A::list([]));

        $html = (string) $this->get('/admin/referrals?status=pending&referrerId='.A::id('referrer'), InPlace::read(ListBar::TARGET))->assertOk()->getContent();
        $bare = (string) $this->get('/admin/referrals')->assertOk()->getContent();

        $this->assertSame(['referrerId' => A::id('referrer'), 'status' => 'pending', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/referrals')[0]['query']);
        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/referrals')[1]['query']);
        $bar = InPlace::part($html, ListBar::PART);
        $this->assertStringContainsString('>Status: Pending<', $bar);
        $this->assertMatchesRegularExpression('#data-testid="pill-referrerId".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set" aria-current="true">Referrer: #s', $bar, 'The member a person\'s page set is on its pill.');
        foreach (['status' => 'Status', 'referrerId' => 'Referrer', 'referredId' => 'Referred person'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $bare, $label.' is on the bar from the start.');
        }
        foreach (['referralStatuses', 'referrerFilter', 'everyReferral'] as $gone) {
            $this->assertStringNotContainsString('data-testid="'.$gone.'"', $html.$bare);
        }
        $list = InPlace::part($html, ListBar::RESULTS);
        $this->assertStringContainsString('status=pending', $this->nextPage($list));
        $this->assertStringContainsString('referrerId='.A::id('referrer'), $this->nextPage($list));
        $this->assertStringContainsString('cursor=moreReferrals', $this->nextPage($list));
        $this->assertStringContainsString('No referral yet.', $bare);
    }

    public function test_the_entry_is_drawn_disabled_for_a_person_who_may_not_list_every_membership(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view']);
        $this->api->respond('GET', '/api/v1/referrals', 403, A::refusal('permissionMissing', 'You may not list memberships.', [], 'members.referral.view'));

        $page = $this->get('/admin/referrals');

        self::assertMenuDisables($page, 'Referrals');
        $page->assertSee('You may not list memberships.');
    }

    /**
     * A day as the API writes it, some time from today by the test's clock.
     *
     * @param  string  $relative  How far from today, as PHP reads it (`-10 days`).
     */
    private static function day(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d');
    }

    /**
     * That day as the page shows it.
     *
     * @param  string  $relative  How far from today, as PHP reads it (`-10 days`).
     */
    private static function shownDay(string $relative): string
    {
        return MembershipWords::day(self::day($relative));
    }

    /**
     * The address of the pager's next page in a part.
     *
     * @param  string  $part  The part, as drawn.
     */
    private function nextPage(string $part): string
    {
        if (preg_match('#href="([^"]+)" rel="next" data-testid="nextPage"#', $part, $next) !== 1) {
            $this->fail('The part draws no next page.');
        }

        return html_entity_decode($next[1]);
    }
}
