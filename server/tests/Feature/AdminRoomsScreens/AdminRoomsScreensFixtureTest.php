<?php

declare(strict_types=1);

namespace Tests\Feature\AdminRoomsScreens;

use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\AdminRoomsScreensFixture;
use Tests\Feature\Rooms\RoomsTestCase;

/**
 * The fixture the browser specs of the rooms and event categories screens build with
 * (docs/codingStandards.md, Tests): its admin signs in with the password given and an authenticator app,
 * and makes, renames and retires a room and a category through the real API; its viewer reads the rooms
 * and is refused making one.
 */
final class AdminRoomsScreensFixtureTest extends RoomsTestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_signs_in_with_the_password_and_keeps_rooms_and_categories_through_the_api(): void
    {
        $admin = $this->app->make(AdminRoomsScreensFixture::class)->admin(self::PASSWORD);
        $headers = $this->callers->admin($admin['person'])['headers'];
        $key = fn (string $word): array => [...$headers, 'Idempotency-Key' => $word.'-'.$this->unknownId()->value];

        $room = $this->callOperation('POST', '/api/v1/rooms', ['name' => 'Room one '.$this->unknownId()->value], $key('room'))->assertStatus(201)->json('id');
        $this->assertIsString($room);
        $this->callOperation('PATCH', '/api/v1/rooms/'.$room, ['name' => 'Room two '.$this->unknownId()->value], $headers)->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/rooms/'.$room, null, $headers)->assertStatus(200);
        $category = $this->callOperation('POST', '/api/v1/eventCategories', ['name' => 'Sample category '.$this->unknownId()->value], $key('category'))->assertStatus(201)->json('id');
        $this->assertIsString($category);
        $this->callOperation('DELETE', '/api/v1/eventCategories/'.$category, null, $headers)->assertStatus(200);
        $permissions = $this->callOperation('GET', '/api/v1/people/'.$admin['person']->public_id.'/permissions?limit=200', null, $headers)->assertOk()->json('items.*.permission');

        $this->assertIsArray($permissions);
        $this->assertContains('events.room.manage', $permissions);
        $this->assertContains('events.category.manage', $permissions);
        $this->assertNotContains('members.person.list', $permissions, 'The role is at none outside events.');
        $this->assertNotContains($room, $this->listedIds($headers), 'The retired room is on no list.');
        $this->assertTrue($this->app->make(Passwords::class)->matches($admin['person'], self::PASSWORD));
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertStringContainsString('@', $admin['address']);
        $this->assertCount(10, $admin['recoveryCodes']);
    }

    public function test_its_viewer_reads_the_rooms_and_is_refused_making_one(): void
    {
        $viewer = $this->app->make(AdminRoomsScreensFixture::class)->viewer(self::PASSWORD);
        $headers = $this->callers->admin($viewer['person'])['headers'];
        $room = $this->rooms->room();

        $this->assertContains($room->id, $this->listedIds($headers));
        $this->callOperation('POST', '/api/v1/rooms', ['name' => 'Room three'], [...$headers, 'Idempotency-Key' => 'viewer-'.$this->unknownId()->value])->assertStatus(403);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($viewer['person']));
    }
}
