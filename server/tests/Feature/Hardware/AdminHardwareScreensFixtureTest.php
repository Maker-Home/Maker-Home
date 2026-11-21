<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\AdminHardwareScreensFixture;

/**
 * The fixture the browser spec of the Hardware page builds with (docs/codingStandards.md, Tests): its
 * admin signs in with the password given and an authenticator app, and adds, sets up, cuts off and
 * retires a reader through the real API; its viewer reads the hardware and is refused adding any.
 */
final class AdminHardwareScreensFixtureTest extends HardwareTestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_signs_in_with_the_password_and_keeps_the_hardware_through_the_api(): void
    {
        $admin = $this->app->make(AdminHardwareScreensFixture::class)->admin(self::PASSWORD);
        $headers = $this->callers->admin($admin['person'])['headers'];

        $reader = $this->reader($headers);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'].'/key', headers: $headers)->assertStatus(200)->assertJsonPath('state', 'revoked');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $headers)->assertStatus(200)->assertJsonPath('state', 'retired');

        $this->assertTrue($this->app->make(Passwords::class)->matches($admin['person'], self::PASSWORD));
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertCount(10, $admin['recoveryCodes']);
    }

    public function test_its_viewer_reads_the_hardware_and_is_refused_adding_any(): void
    {
        $viewer = $this->app->make(AdminHardwareScreensFixture::class)->viewer(self::PASSWORD);
        $headers = $this->callers->admin($viewer['person'])['headers'];

        $this->callOperation('GET', '/api/v1/hardware', headers: $headers)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader', 'type' => 'reader'], $headers)->assertStatus(403);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($viewer['person']));
    }
}
