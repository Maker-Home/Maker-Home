<?php

declare(strict_types=1);

namespace Tests\Feature\AdminScreens;

use App\Enums\Catalogue\Permission;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantReader;
use App\Services\RateLimits\BlockedAddresses;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Permissions\PermissionHolderGrants;
use App\Support\RateLimits\IpAddress;
use Database\Fixtures\SecurityScreensFixture;
use Tests\Feature\SignInPages\SignInPagesTestCase;

/**
 * The fixture the admin screens' browser specs for roles, keys, clients, sessions and limits build with
 * (docs/codingStandards.md, Tests): its admin signs in with the password given, holds the global admin
 * permission and has an authenticator app; its member signs in and holds nothing; its role is held by the
 * person it says; its key holds what it was given; its block refuses its range.
 */
final class SecurityScreensFixtureTest extends SignInPagesTestCase
{
    public function test_what_it_makes_is_what_the_specs_lean_on(): void
    {
        $fixture = $this->app->make(SecurityScreensFixture::class);
        $holdings = $this->app->make(RoleGrantReader::class);

        $admin = $fixture->systemAdmin(self::PASSWORD);
        $member = $fixture->member(self::PASSWORD);
        $held = $fixture->grantedRole();
        $key = $fixture->integrationKey();
        $block = $fixture->blockedAddress();

        $holders = array_map(static fn (PermissionHolderGrants $holderGrants): int => $holderGrants->person->id, $holdings->listHolders(Permission::SystemGlobalAdmin));
        $this->assertContains($admin['person']->id, $holders);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertNotSame('', $admin['authenticatorSecret']);
        $this->assertCount(10, $admin['recoveryCodes']);
        $this->assertNotContains($member['person']->id, $holders);
        $this->assertSame($member['person']->display_name, $member['name']);
        $this->assertNotSame('/signIn', $this->pathOf($this->signInWithPassword($member['address'])));
        $this->assertSame($held['person']->id, $held['givenRole']->person_id);
        $this->assertSame([Permission::SystemRoleView], $this->app->make(IntegrationKeyService::class)->listGrantedPermissions($key->publicId()));
        $this->assertStringStartsWith(SecurityScreensFixture::BLOCKED_PREFIX, $block->range, 'The block is in a range no test sends from.');
        $address = IpAddress::parse(explode('/', $block->range)[0]);
        $this->assertNotNull($address);
        $this->assertNotNull($this->app->make(BlockedAddresses::class)->blocked([$address]));
    }
}
