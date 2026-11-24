<?php

declare(strict_types=1);

namespace Tests\Feature\AdminEventCategoriesScreens;

use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\AdminEventCategoriesScreensFixture;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The fixture the browser specs of the event categories screens build with (docs/codingStandards.md,
 * Tests): its admin signs in with the password given and an authenticator app, and makes and retires a
 * category through the real API; its viewer is refused making one.
 */
final class AdminEventCategoriesScreensFixtureTest extends MembershipsTestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_signs_in_with_the_password_and_keeps_categories_through_the_api(): void
    {
        $admin = $this->app->make(AdminEventCategoriesScreensFixture::class)->admin(self::PASSWORD);
        $headers = $this->callers->admin($admin['person'])['headers'];

        $category = $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => 'Sample category '.$this->unknownId()->value], [...$headers, 'Idempotency-Key' => 'category-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $this->assertIsString($category);
        $this->callOperationFromRead('DELETE', '/api/v1/eventCategories/'.$category, null, $headers)->assertStatus(200);
        $permissions = $this->callOperation('GET', '/api/v1/people/'.$admin['person']->public_id.'/permissions?limit=200', null, $headers)->assertOk()->json('items.*.permission');

        $this->assertIsArray($permissions);
        $this->assertContains('events.eventCategory.create', $permissions);
        $this->assertNotContains('members.personList.view', $permissions, 'The role is at none outside events.');
        $this->assertTrue($this->app->make(Passwords::class)->matches($admin['person'], self::PASSWORD));
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertStringContainsString('@', $admin['address']);
        $this->assertCount(10, $admin['recoveryCodes']);
    }

    public function test_its_viewer_is_refused_making_a_category(): void
    {
        $viewer = $this->app->make(AdminEventCategoriesScreensFixture::class)->viewer(self::PASSWORD);
        $headers = $this->callers->admin($viewer['person'])['headers'];

        $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => 'Sample category three'], [...$headers, 'Idempotency-Key' => 'viewer-'.$this->unknownId()->value])->assertStatus(403);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($viewer['person']));
    }
}
