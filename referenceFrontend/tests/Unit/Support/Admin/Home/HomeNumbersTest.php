<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Home;

use App\ApiClient\Metric;
use App\ApiClient\MetricUnit;
use App\ApiClient\PermissionKey;
use App\Support\Admin\Home\HomeNumber;
use App\Support\Admin\Home\HomeNumbers;
use Illuminate\Contracts\Routing\UrlGenerator;
use PHPUnit\Framework\TestCase;

final class HomeNumbersTest extends TestCase
{
    public function test_a_tile_is_given_only_to_a_person_who_holds_each_of_its_permissions_in_position(): void
    {
        $numbers = new HomeNumbers;
        $numbers->add(new HomeNumber('later', 20, [PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView]));
        $numbers->add(new HomeNumber('both', 10, [PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView]));
        $numbers->add(new HomeNumber('first', 5, [PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView], 'second'));

        $given = $numbers->for(static fn (PermissionKey $permission): bool => $permission === PermissionKey::MembersMembershipList);

        $this->assertSame(['first', 'later'], array_map(static fn (HomeNumber $number): string => $number->metricKey, $given));
        $this->assertSame(['first', 'second'], $given[0]->keys(), 'A tile asks for its own metric and its second line\'s.');
        $this->assertSame(['later'], $given[1]->keys());
        $this->assertNull($given[1]->href($this->createStub(UrlGenerator::class), new Metric('later', '"r77c5f35a781a4cbb2a76dbab6636a49f"', 'Later', 'Counted later.', MetricUnit::Count, 1, null, null, null, null, null, false)), 'A tile with no route leads nowhere.');
    }

    public function test_two_tiles_may_not_show_one_metric(): void
    {
        $numbers = new HomeNumbers;
        $numbers->add(new HomeNumber('one', 10, []));

        $this->expectException(\LogicException::class);
        $numbers->add(new HomeNumber('one', 20, []));
    }
}
