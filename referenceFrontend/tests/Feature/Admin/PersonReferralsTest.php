<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;

/**
 * A person's referrals on their admin page (docs/design.md REF-1, REF-4), with the client faked: in the
 * Memberships card, "Referred by" the member who referred them, leading to that member's page, with the
 * referral's status, and "{n} referrals", leading to the list of referrals kept to the referrals they made,
 * drawn disabled for a caller who may not list every membership; and neither where the server answers none.
 */
final class PersonReferralsTest extends AdminTestCase
{
    /** The person at the API. */
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    /** The person's page. */
    private const string PAGE = '/admin/people/'.self::OTHER;

    /** The member who referred them. */
    private const string REFERRER = 'ReferrerReferrerRefer1';

    /**
     * The person, with their memberships drawn and their referrals as given.
     *
     * @param  array<string, mixed>  $referrals  Their referral fields.
     * @return array<string, mixed>
     */
    private static function personWith(array $referrals): array
    {
        return self::person(self::OTHER, ['memberships' => [], 'included' => new \stdClass, 'includable' => ['messages', 'agreements'], 'includeWaiting' => [], ...$referrals]);
    }

    public function test_the_memberships_card_shows_who_referred_them_and_how_many_they_referred(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView);
        $this->api->answer('GET', self::PERSON, 200, self::personWith([
            'referrals' => ['pending' => 1, 'rewarded' => 2, 'noReward' => 0],
            'referredBy' => ['referralId' => 'ReferralReferralRefer1', 'referrer' => ['id' => self::REFERRER, 'etag' => '"r00000000000000000000000000000000"', 'name' => 'Sample Referrer'], 'status' => 'rewarded'],
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['data-testid="memberships"', 'Referred by', 'href="http://localhost/admin/people/'.self::REFERRER.'"', 'Sample Referrer', 'Rewarded',
            'href="http://localhost/admin/referrals?referrerId='.self::OTHER.'"', '3 referrals'], false);
    }

    public function test_referrals_made_are_drawn_disabled_for_a_caller_who_may_not_list_every_membership(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::personWith(['referrals' => ['pending' => 1, 'rewarded' => 0, 'noReward' => 0]]));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'referralsMade');
        $page->assertSee('1 referral');
    }

    public function test_a_person_who_was_referred_by_nobody_and_referred_nobody_shows_neither(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView);
        $this->api->answer('GET', self::PERSON, 200, self::personWith(['referrals' => ['pending' => 0, 'rewarded' => 0, 'noReward' => 0], 'referredBy' => null]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('data-testid="memberships"', false)->assertDontSee('data-testid="personReferrals"', false)->assertDontSee('Referred by');
    }
}
