<?php

declare(strict_types=1);

namespace Tests\Feature\SystemScreens;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Scheduling\ScheduledJobs;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\SystemScreensFixture;
use Tests\TestCase;

/**
 * The fixture the browser specs of the system's admin screens build with, called through the stage's
 * fixture address as a spec calls it (docs/codingStandards.md, Tests): its admin holds the system's
 * powers and signs in with the password given and an authenticator app, and its job stands on the schedule.
 */
final class SystemScreensFixtureTest extends TestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_is_a_system_admin_who_signs_in_with_the_password_given(): void
    {
        $response = $this->postJson('/stage/fixtures/systemScreens/admin', ['arguments' => ['password' => self::PASSWORD]])->assertOk();

        $personId = $response->json('made.person.publicId');
        $this->assertIsString($personId);
        $this->assertIsString($response->json('made.address'));
        $person = $this->app->make(PersonRepository::class)->find($personId);
        $this->assertNotNull($person);
        $given = $this->app->make(RoleGrantReader::class)->of($person->id)->granted;
        foreach ([Permission::SystemGlobalAdmin, Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemScheduledJobCreate, Permission::SystemScheduledJobDelete, Permission::SystemAuditEntryView, Permission::SystemLogEntryView, Permission::SystemBackupView] as $permission) {
            $this->assertArrayHasKey($permission->value, $given);
        }
        $this->assertTrue($this->app->make(Passwords::class)->has($person));
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($person));
        $this->assertIsString($response->json('made.authenticatorSecret'));
        $this->assertCount(10, $response->json('made.recoveryCodes'));
    }

    public function test_its_job_stands_on_the_schedule(): void
    {
        $response = $this->postJson('/stage/fixtures/systemScreens/scheduledJob', ['arguments' => []])->assertOk();

        $publicId = $response->json('made.publicId');
        $this->assertIsString($publicId);
        $row = $this->app->make(ScheduledJobs::class)->find($publicId);
        $this->assertNotNull($row);
        $this->assertSame(SystemScreensFixture::JOB, $row->job);
    }
}
