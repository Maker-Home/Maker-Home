<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Referrals\ShowReferrals;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A member's Referrals page (docs/design.md REF-1, REF-4, SEC-10), with the client faked: the entry of the
 * member's menu, offered while the organization offers referrals and left out while it does not, and drawn
 * disabled for a person without the permission for their own referrals, whose page draws "Get my link"
 * disabled and says why; "Get my link" in place, then the link with Copy, or the code alone where the server
 * gives no link; how many are pending and rewarded, and the rows, each with the day joined and its status,
 * with nobody referred drawn; and a refusal of the press in the server's words in the card.
 */
final class ReferralsTest extends PortalTestCase
{
    /** The permissions good standing gives a member for their own referrals and their own link, as the read of who is calling lists them. */
    private const array OWN = ['members.personReferral.mine.view', 'members.referralCode.mine.edit'];

    /** A sample code, as the server writes one. */
    private const string CODE = 'K7M2Q9XR';

    /** The link the server answers with the code. */
    private const string LINK = 'https://frontend.example.org/join?referral=K7M2Q9XR';

    /**
     * Sign a member in while the organization offers referrals, or not.
     *
     * @param  bool  $on  Whether the organization offers referrals.
     * @param  array<string, mixed>  $fields  Fields of their record in place of the defaults.
     * @param  list<string>  $permissions  What the read of who is calling says they hold.
     * @param  bool  $member  Whether the read of who is calling says they are a member in good standing.
     */
    private function signIn(bool $on, array $fields = [], array $permissions = self::OWN, bool $member = true): void
    {
        // Answered first, before the one the sign-in scripts, so that the page's one read of it is this.
        $this->api->answer('GET', '/api/v1/organization', 200, ['referralsOn' => $on] + A::organization());
        $this->signInAsMember(['referralCode' => null, 'referrals' => ['pending' => 0, 'rewarded' => 0, 'noReward' => 0], 'referredBy' => null, ...$fields], permissions: $permissions, token: ['member' => $member]);
    }

    /**
     * One referral of the member's, as the server answers it, with the person referred where a caller may see them.
     *
     * @param  string  $word  A word its id is made from.
     * @param  string  $status  Where it stands.
     * @param  string  $joinedOn  How long ago they joined, as PHP reads it.
     * @return array<string, mixed>
     */
    private function referral(string $word, string $status, string $joinedOn): array
    {
        return ['id' => A::id($word), 'etag' => '"r00000000000000000000000000000000"', 'referrer' => A::personSummary('signedIn', 'Sample Member'), 'referred' => A::personSummary($word.'Person', 'Referred Sample Person'),
            'code' => self::CODE, 'joinedOn' => self::day($joinedOn), 'status' => $status];
    }

    /**
     * The member's referrals at the API.
     */
    private function referrals(): string
    {
        return '/api/v1/people/'.$this->personId.'/referrals';
    }

    /**
     * The member's code at the API.
     */
    private function code(): string
    {
        return '/api/v1/people/'.$this->personId.'/referralCode';
    }

    public function test_the_menu_offers_referrals_while_the_organization_offers_them(): void
    {
        $this->signIn(true);
        $this->api->answer('GET', $this->referrals(), 200, A::list([]));

        $page = $this->get('/portal/referrals');

        self::assertPortalPage($page);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="'.preg_quote(url('/portal/referrals'), '#').'"\s+aria-current="page"\s*><span class="nav-link-title">Referrals</span>#', self::barOf($page));
    }

    public function test_while_the_organization_offers_no_referrals_the_entry_is_left_out_and_the_page_is_not_found(): void
    {
        $this->signIn(false);

        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/listSubscriptions', 200, ['etag' => '"r37507e93f681f608cf3b401173701ab4"', 'addressKnown' => true, 'unsubscribedFromEveryList' => false, 'lists' => []]);
        $lists = $this->get('/portal/lists')->assertOk();
        $this->assertStringContainsString('>Billing</span>', self::barOf($lists), 'The bar read is the real one.');
        $this->assertStringNotContainsString('>Referrals</span>', self::barOf($lists));
        $this->signIn(false);
        $this->get('/portal/referrals')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', $this->referrals()));
    }

    public function test_without_the_permission_the_entry_and_get_my_link_are_drawn_disabled_and_nothing_is_read(): void
    {
        $this->signIn(true, permissions: [], member: false);

        $page = $this->get('/portal/referrals');

        self::assertPortalPage($page);
        self::assertMenuDisables($page, 'Referrals');
        self::assertControlDisabled($page, 'getReferralLink');
        $page->assertSeeText(ShowReferrals::FOR_MEMBERS);
        $this->assertSame([], $this->api->callsTo('GET', $this->referrals()), 'Nothing of the referrals is read.');
        $this->assertSame([], $this->api->callsTo('PUT', $this->code()));
    }

    public function test_get_my_link_acts_in_place_and_the_card_then_draws_the_link_with_copy_and_the_code(): void
    {
        $this->signIn(true);
        $this->api->answer('GET', $this->referrals(), 200, A::list([]));
        $html = (string) $this->get('/portal/referrals')->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-target="'.ShowReferrals::LINK.'"', $html);
        $this->assertSame([], $this->api->callsTo('PUT', $this->code()), 'Opening the page makes no code.');

        $this->api->answer('PUT', $this->code(), 200, ['code' => self::CODE, 'link' => self::LINK]);
        $this->call('PUT', '/portal/referrals/code', [], [], [], InPlace::pressed(ShowReferrals::LINK, url('/portal/referrals')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/referrals'));
        $this->assertCount(1, $this->api->callsTo('PUT', $this->code()));

        $this->drawAfresh();
        $this->signIn(true, ['referralCode' => self::CODE]);
        $this->api->answer('PUT', $this->code(), 200, ['code' => self::CODE, 'link' => self::LINK]);
        $this->api->answer('GET', $this->referrals(), 200, A::list([]));
        $page = (string) $this->get('/portal/referrals', InPlace::read(ShowReferrals::LINK))->assertOk()->getContent();

        $card = InPlace::part($page, ShowReferrals::LINK);
        $this->assertStringContainsString('value="'.self::LINK.'"', $card);
        $this->assertStringContainsString('data-mh-copy="referralLinkAddress"', $card);
        $this->assertStringContainsString('<code data-testid="referralCode">'.self::CODE.'</code>', $card);
        $this->assertStringNotContainsString('getReferralLink', $card);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your referral link is ready.</div>', $page);
        $this->assertStringContainsString('/assets/copy.js', $page);
    }

    public function test_where_the_server_gives_no_link_the_code_is_drawn_alone(): void
    {
        $this->signIn(true, ['referralCode' => self::CODE]);
        $this->api->answer('PUT', $this->code(), 200, ['code' => self::CODE, 'link' => null]);
        $this->api->answer('GET', $this->referrals(), 200, A::list([]));

        $card = InPlace::part((string) $this->get('/portal/referrals')->assertOk()->getContent(), ShowReferrals::LINK);

        $this->assertStringContainsString('<code data-testid="referralCode">'.self::CODE.'</code>', $card);
        $this->assertStringNotContainsString('data-mh-copy', $card);
        $this->assertStringNotContainsString('referralLinkAddress', $card);
    }

    public function test_the_counts_and_each_referral_with_its_day_and_status_and_nobody_referred_drawn(): void
    {
        $this->signIn(true, ['referralCode' => self::CODE, 'referrals' => ['pending' => 1, 'rewarded' => 1, 'noReward' => 1]]);
        $this->api->answer('PUT', $this->code(), 200, ['code' => self::CODE, 'link' => self::LINK]);
        $this->api->answer('GET', $this->referrals(), 200, A::list([
            $this->referral('newest', 'pending', '-5 days'),
            $this->referral('middle', 'rewarded', '-120 days'),
            $this->referral('oldest', 'noReward', '-200 days'),
        ], 'moreReferrals'));

        $page = $this->get('/portal/referrals');

        self::assertPortalPage($page);
        $list = InPlace::part((string) $page->getContent(), ShowReferrals::LIST);
        $this->assertStringContainsString('1 pending, 1 rewarded', $list);
        $this->assertSame(3, substr_count($list, 'data-testid="referralRow"'));
        $this->assertMatchesRegularExpression('#'.preg_quote(MembershipWords::day(self::day('-5 days')), '#').'.*?>Pending<.*?>Rewarded<.*?>No reward<#s', $list);
        $this->assertStringNotContainsString('Referred Sample Person', (string) $page->getContent(), 'The person referred is never drawn.');
        $this->assertStringContainsString('cursor=moreReferrals', $list);
        $this->assertStringContainsString('data-mh-target="'.ShowReferrals::LIST.'"', $list);
    }

    public function test_a_refused_get_my_link_is_drawn_in_the_card_in_the_servers_words(): void
    {
        $this->signIn(true);
        $this->api->answer('PUT', $this->code(), 422, A::refusal('referralsOff', 'Referrals are not offered just now.'));

        $this->call('PUT', '/portal/referrals/code', [], [], [], InPlace::pressed(ShowReferrals::LINK, url('/portal/referrals')))->assertRedirect('/portal/referrals');

        $this->api->answer('GET', $this->referrals(), 200, A::list([]));
        $card = InPlace::part((string) $this->get('/portal/referrals', InPlace::read(ShowReferrals::LINK))->assertOk()->getContent(), ShowReferrals::LINK);
        $this->assertMatchesRegularExpression('#data-testid="referralLinkRefused">.*?Referrals are not offered just now\.#s', $card);
    }
}
