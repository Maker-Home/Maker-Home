<?php

declare(strict_types=1);

namespace Tests\Feature\PortalGround;

use App\Contracts\People\GuardianshipRepository;
use App\Enums\Memberships\MembershipStatus;
use App\Models\People\Person;
use App\Services\Memberships\MembershipStatusService;
use Database\Fixtures\PortalGroundScreensFixture;
use Psr\Clock\ClockInterface;
use Tests\Feature\SignInPages\SignInPagesTestCase;

/**
 * The fixture the portal's browser specs for the shell, the profile and the security page build with
 * (docs/codingStandards.md, Tests): its member signs in with the password given and is in good standing
 * today; its guardian and its child each sign in with it, the child is under 18 and the guardian is
 * theirs.
 */
final class PortalGroundScreensFixtureTest extends SignInPagesTestCase
{
    public function test_its_member_signs_in_and_is_in_good_standing(): void
    {
        $member = $this->app->make(PortalGroundScreensFixture::class)->member(self::PASSWORD);

        $this->assertNotSame('/signIn', $this->pathOf($this->signInWithPassword($member['address'])));
        $this->assertSame($member['person']->id, $member['membership']->person_id);
        $statuses = $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt([$member['membership']], $this->app->make(ClockInterface::class)->now());
        $this->assertSame(MembershipStatus::Good, $statuses[$member['membership']->id]);
    }

    public function test_its_guardian_and_child_each_sign_in_and_are_tied(): void
    {
        $made = $this->app->make(PortalGroundScreensFixture::class)->guardianAndChild(self::PASSWORD);

        $this->assertNotSame('/signIn', $this->pathOf($this->signInWithPassword($made['guardianAddress'])));
        $this->cookie = null;
        $this->assertNotSame('/signIn', $this->pathOf($this->signInWithPassword($made['childAddress'])));
        $guardians = array_map(static fn (Person $guardian): int => $guardian->id, $this->app->make(GuardianshipRepository::class)->getGuardians($made['child']));
        $this->assertSame([$made['guardian']->id], $guardians);
    }
}
