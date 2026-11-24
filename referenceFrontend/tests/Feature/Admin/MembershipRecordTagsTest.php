<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowMembership;
use App\Support\Admin\MembershipWords;
use Tests\Support\InPlace;

/**
 * A membership's forms send back the version tag of the membership as the page read it, in If-Match
 * (docs/design.md API-26, App\Support\Admin\RecordTags), and a save over a version changed since is drawn
 * in place in the server's words, with the page drawn again from the membership as it now stands.
 */
final class MembershipRecordTagsTest extends AdminTestCase
{
    /** A membership's id. */
    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** A newer version tag of the membership than the one the page was drawn with. */
    private const string NEWER = '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"';

    /** The server's words for a save over a version changed since. */
    private const string CHANGED = 'Someone changed this since you opened it. Open it again and make your change there.';

    public function test_cancel_sends_the_tag_the_page_was_drawn_with_and_a_change_made_since_is_drawn_in_its_box_with_the_membership_as_it_stands(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangePreview);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $drawn = self::membership(self::MEMBERSHIP);
        $this->api->answer('GET', $path, 200, $drawn);
        $this->api->answer('PUT', $path.'/cancellation', 412, self::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', $path, 200, [...self::membership(self::MEMBERSHIP, ['paidThrough' => self::on('+50 days')]), 'etag' => self::NEWER]);

        $before = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'membershipHead');
        $this->call('POST', $page.'/cancel', ['etag' => $drawn['etag']], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))->assertRedirect($page);
        $after = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('PUT', $path.'/cancellation')[0]['headers']['If-Match'] ?? null);
        $head = InPlace::part($after, 'membershipHead');
        $this->assertStringContainsString(self::CHANGED, $head, 'The refusal is drawn in the box that was pressed.');
        $this->assertStringContainsString($hidden, $head, 'The box keeps the tag it was sent with until the membership is opened again.');
        $this->assertStringContainsString(MembershipWords::day(self::on('+50 days')), InPlace::part($after, 'membershipSummary'), 'The page is drawn from the membership as it now stands.');
    }
}
