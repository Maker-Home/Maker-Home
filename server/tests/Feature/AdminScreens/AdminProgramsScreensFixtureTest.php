<?php

declare(strict_types=1);

namespace Tests\Feature\AdminScreens;

use App\Enums\Catalogue\Permission;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\AdminProgramsScreensFixture;
use Tests\Feature\Programs\ProgramsTestCase;

/**
 * The fixture the browser specs of the admin screens for programs build with: its admin signs in with the
 * password and an authenticator app and may manage programs through the real API, its viewer may see them
 * and change none, and its two programs are today's two shapes, as readProgram answers them.
 */
final class AdminProgramsScreensFixtureTest extends ProgramsTestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_manages_programs_and_its_viewer_only_sees_them(): void
    {
        $fixture = $this->app->make(AdminProgramsScreensFixture::class);
        $admin = $fixture->admin(self::PASSWORD);
        $viewer = $fixture->viewer(self::PASSWORD);
        $adminCalls = $this->callers->admin($admin['person'])['headers'];
        $viewerCalls = $this->callers->admin($viewer['person'])['headers'];

        $made = $this->callOperation('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Sample program'], $this->making($adminCalls))->assertStatus(201);
        $this->callOperation('GET', '/api/v1/programs/'.$made->json('id'), null, $viewerCalls)->assertOk()->assertJsonPath('name', 'Sample program');
        $this->callOperation('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Sample program'], $this->making($viewerCalls))->assertStatus(403)->assertJsonPath('error.permission', 'events.program.create');

        foreach ([$admin, $viewer] as $made) {
            $this->assertTrue($this->app->make(Passwords::class)->matches($made['person'], self::PASSWORD));
            $this->assertStringContainsString('@', $made['address']);
            $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($made['person']));
            $this->assertCount(10, $made['recoveryCodes']);
        }
        $this->assertNotSame($admin['address'], $viewer['address']);
    }

    public function test_its_two_programs_are_a_class_for_members_and_a_class_with_two_prices_and_a_fee(): void
    {
        $fixture = $this->app->make(AdminProgramsScreensFixture::class);
        [, $as] = $this->signedIn([Permission::EventsProgramView]);

        $members = $this->callOperation('GET', '/api/v1/programs/'.$fixture->forMembers()->public_id, null, $as)->assertOk();
        $twoPrices = $this->callOperation('GET', '/api/v1/programs/'.$fixture->withTwoPrices()->public_id, null, $as)->assertOk();

        $members->assertJsonPath('pricingLevels.0.memberPrice', self::money(0))->assertJsonPath('pricingLevels.0.nonmemberPrice', null)->assertJsonPath('pricingLevels.0.materialsFee', null)->assertJsonPath('seats', 4);
        $twoPrices->assertJsonPath('pricingLevels.0.memberPrice', self::money(2000))->assertJsonPath('pricingLevels.0.nonmemberPrice', self::money(3500))->assertJsonPath('pricingLevels.0.materialsFee', self::money(1500));
        $this->assertStringStartsWith('Safety class one ', (string) $members->json('name'));
        $this->assertStringStartsWith('Make and take class ', (string) $twoPrices->json('name'));
    }
}
