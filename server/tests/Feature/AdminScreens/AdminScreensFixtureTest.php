<?php

declare(strict_types=1);

namespace Tests\Feature\AdminScreens;

use App\Models\Memberships\Plan;
use App\Services\SecondFactor\SecondFactorService;
use Database\Fixtures\AdminScreensFixture;
use Tests\Feature\Tasks\TasksTestCase;

/**
 * The fixture the admin screens' browser specs build with: its admin has an authenticator app and may do what the screens offer
 * through the real API, sees the young person it makes in the guardian missing task list, and finds the two
 * lookalikes as each other's possible duplicates; and the class of instructor pay it makes leaves a line of
 * each of its two instructors waiting for approval.
 */
final class AdminScreensFixtureTest extends TasksTestCase
{
    public function test_its_admin_works_the_screens_people_through_the_api(): void
    {
        $fixture = $this->app->make(AdminScreensFixture::class);
        $admin = $fixture->admin('a sample password long enough');
        $minor = $fixture->minorWithoutGuardian('Young Sample '.$this->ids->next()->value);
        $pair = $fixture->lookalikes('Twin Sample '.$this->ids->next()->value);
        $headers = $this->callers->admin($admin['person'])['headers'];

        $permissions = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/people/'.$admin['person']->public_id.'/permissions?'.http_build_query(['limit' => 200, ...($cursor === null ? [] : ['cursor' => $cursor])]), null, $headers)->assertOk();
            $permissions = [...$permissions, ...(array) $page->json('items.*.permission')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $taskList = $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?limit=200', null, $headers)->assertOk()->json('items.*.record.id');
        $duplicates = $this->callOperation('GET', '/api/v1/people/'.$pair['kept']->public_id.'/possibleDuplicates', null, $headers)->assertOk()->json('items.*.id');

        foreach (['members.person.identify', 'members.personList.view', 'members.person.suspend', 'members.person.reinstate', 'members.person.mergeWithSignIn', 'members.freeMonthGrant.create', 'members.freeMonthGrant.delete', 'members.membership.create', 'members.membership.end', 'members.plan.create', 'members.plan.edit', 'system.globalAdmin'] as $permission) {
            $this->assertContains($permission, $permissions);
        }
        $this->assertIsArray($taskList);
        $this->assertContains($minor->public_id, $taskList);
        $this->assertSame([$pair['merged']->public_id], $duplicates);
        $this->assertStringContainsString('@', $admin['address']);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertCount(10, $admin['recoveryCodes']);
        $this->assertInstanceOf(Plan::class, $fixture->plan());
        $this->assertSame('Named Sample', $fixture->personNamed('Named Sample')->display_name);
    }

    public function test_its_class_of_instructor_pay_leaves_two_lines_waiting(): void
    {
        $fixture = $this->app->make(AdminScreensFixture::class);
        $admin = $fixture->admin('a sample password long enough');
        $made = $fixture->instructorPayClass();
        $headers = $this->callers->admin($admin['person'])['headers'];

        $lines = (array) $this->callOperation('GET', '/api/v1/instructorEarnings?status=waiting&eventId='.$made['event']->public_id, null, $headers)->assertOk()->json('items');

        $this->assertNotNull($made['event']->attendance_submitted_at);
        $this->assertEqualsCanonicalizing([$made['first']->public_id, $made['second']->public_id], array_column(array_column($lines, 'instructor'), 'id'));
        $this->assertSame([2500, 2500], array_column(array_column($lines, 'amount'), 'amount'));
    }
}
