<?php

declare(strict_types=1);

namespace Tests\Feature\AdminScreens;

use App\Models\Memberships\Plan;
use App\Services\SecondFactor\SecondFactorService;
use Database\Fixtures\AdminScreensFixture;
use Tests\Feature\Queues\QueuesTestCase;

/**
 * The fixture the admin screens' browser specs build with: its admin has an authenticator app and may do what the screens offer
 * through the real API, sees the young person it makes in the guardian missing queue, and finds the two
 * lookalikes as each other's possible duplicates.
 */
final class AdminScreensFixtureTest extends QueuesTestCase
{
    public function test_its_admin_works_the_screens_people_through_the_api(): void
    {
        $fixture = $this->app->make(AdminScreensFixture::class);
        $admin = $fixture->admin('a sample password long enough');
        $minor = $fixture->minorWithoutGuardian('Young Sample '.$this->ids->next()->value);
        $pair = $fixture->lookalikes('Twin Sample '.$this->ids->next()->value);
        $headers = $this->callers->admin($admin['person'])['headers'];

        $permissions = $this->callOperation('GET', '/api/v1/people/'.$admin['person']->public_id.'/permissions?limit=200', null, $headers)->assertOk()->json('items.*.permission');
        $queue = $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?limit=200', null, $headers)->assertOk()->json('items.*.record.id');
        $duplicates = $this->callOperation('GET', '/api/v1/people/'.$pair['kept']->public_id.'/possibleDuplicates', null, $headers)->assertOk()->json('items.*.id');

        $this->assertIsArray($permissions);
        foreach (['members.person.list', 'members.person.suspend', 'members.person.mergeWithSignIn', 'members.membership.assign', 'money.plan.manage', 'system.globalAdmin'] as $permission) {
            $this->assertContains($permission, $permissions);
        }
        $this->assertIsArray($queue);
        $this->assertContains($minor->public_id, $queue);
        $this->assertSame([$pair['merged']->public_id], $duplicates);
        $this->assertStringContainsString('@', $admin['address']);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertCount(10, $admin['recoveryCodes']);
        $this->assertInstanceOf(Plan::class, $fixture->plan());
        $this->assertSame('Named Sample', $fixture->personNamed('Named Sample')->display_name);
    }
}
