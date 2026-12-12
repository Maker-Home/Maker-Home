<?php

declare(strict_types=1);

namespace Tests\Feature\Feedback;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SignIn\SignInFactor;
use App\Jobs\Feedback\DeleteClosedFeedbackFiles;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Feedback\FeedbackFiles;
use App\Services\Files\StoredFiles;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Tasks\TaskListSettings;
use App\Support\ActedBy;
use App\Support\Feedback\FeedbackSettings;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * Working feedback reports (docs/design.md ADM-19, QUE-2, QUE-3): an admin closes a new report as done or
 * declined and reopens a closed one, under the permissions to close and to reopen, and deletes one under the
 * permission to delete; a report is an item of the Feedback task list, worked by System admin, while it is new;
 * and a closed report's screenshot and recording are deleted the set number of days after it closed, by a
 * daily job, the report itself staying.
 */
final class FeedbackClosingTest extends FeedbackTestCase
{
    public function test_an_admin_closes_a_report_as_done_and_reopens_it_and_a_close_the_other_way_is_refused(): void
    {
        $id = $this->sent();
        [$admin, $as] = $this->signedIn(self::WORKING);

        $closed = $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'done'], $as)->assertStatus(200)
            ->assertJsonPath('status', 'done')->assertHeader('Cache-Control', 'no-store');
        $this->assertRespondsAsDeclared($closed);
        $this->assertNotNull($closed->json('closedAt'));
        $this->assertSame($admin->id, $this->record($id)->closed_by_person_id);
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'done'], $as)->assertStatus(200)->assertJsonPath('status', 'done');
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'declined'], $as)->assertStatus(409)->assertJsonPath('error.code', 'reportClosed');

        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/reopen', headers: $as)->assertStatus(200)->assertJsonPath('status', 'new')->assertJsonPath('closedAt', null);
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'declined'], $as)->assertStatus(200)->assertJsonPath('status', 'declined');
        $this->assertSame(4, DB::table('audit_entries')->where('record_public_id', $id)->distinct()->count('sequence'), 'Made, closed, reopened and closed again, each in the trail.');
    }

    public function test_closing_reopening_and_deleting_each_need_their_own_permission(): void
    {
        $id = $this->sent();
        [, $viewer] = $this->signedIn([Permission::SystemFeedbackReportView, Permission::MembersPersonView]);
        [, $closer] = $this->signedIn([Permission::SystemFeedbackReportView, Permission::SystemFeedbackReportClose, Permission::MembersPersonView]);

        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'done'], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'system.feedbackReport.close');
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'done'], $closer)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/reopen', headers: $closer)->assertStatus(403)->assertJsonPath('error.permission', 'system.feedbackReport.reopen');
        $this->callOperationFromRead('DELETE', '/api/v1/feedbackReports/'.$id, headers: $closer)->assertStatus(403)->assertJsonPath('error.permission', 'system.feedbackReport.delete');
        $this->callOperation('POST', '/api/v1/feedbackReports/'.$this->unknownId()->value.'/close', ['status' => 'done'], [...$viewer, 'If-Match' => '"x"'])->assertStatus(403);
        $this->assertSame('done', $this->record($id)->closed_as?->value);
    }

    public function test_a_new_report_is_an_item_of_the_feedback_task_list_about_its_sender_until_it_is_closed(): void
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::Feedback);
        $this->assertNotNull($taskList);
        $this->assertSame(['Feedback', ['System admin']], [$taskList->name, $taskList->startingRoles]);
        [$sender, $as] = $this->signedIn();
        $id = (string) $this->send($this->report(), $as)->assertStatus(201)->json('id');
        [, $admin] = $this->signedIn(self::WORKING);
        $holder = $this->holder();

        $item = $this->items($holder)[$id] ?? null;
        $this->assertIsArray($item);
        $this->assertSame(['type' => 'feedbackReport', 'id' => $id], self::withoutTags($item['record']));
        $this->assertSame($sender->public_id, $item['person']['id']);

        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$id.'/close', ['status' => 'declined'], $admin)->assertStatus(200);

        $this->assertArrayNotHasKey($id, $this->items($holder));
        $this->assertNull($taskList->reader()->find($this->record($id)->publicId()));
    }

    public function test_a_closed_reports_files_are_deleted_the_set_days_after_it_closed_and_the_report_stays(): void
    {
        $daily = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->expression === '0 0 * * *') {
                $daily[] = BuiltInSchedule::keyOf($event);
            }
        }
        $this->assertContains(DeleteClosedFeedbackFiles::class, $daily);
        $start = now()->utc()->addYear()->startOfHour();
        $this->travelTo($start);
        $old = $this->sent(withFiles: true);
        $recent = $this->sent(withFiles: true);
        $new = $this->sent(withFiles: true);
        [, $admin] = $this->signedIn(self::WORKING);
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$old.'/close', ['status' => 'done'], $admin)->assertStatus(200);
        $this->travelTo($start->copy()->addDays(10));
        [, $admin] = $this->signedIn(self::WORKING);
        $this->callOperationFromRead('POST', '/api/v1/feedbackReports/'.$recent.'/close', ['status' => 'done'], $admin)->assertStatus(200);

        $this->travelTo($start->copy()->addDays(FeedbackSettings::DEFAULT_FILE_KEEP_DAYS)->addHour());
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->app->call([new DeleteClosedFeedbackFiles, 'handle']);

        $this->assertSame([0, 2, 2], array_map(fn (string $id): int => $this->filesOf($id), [$old, $recent, $new]));
        [, $admin] = $this->signedIn(self::WORKING);
        $this->callOperation('GET', '/api/v1/feedbackReports/'.$old, headers: $admin)->assertStatus(200)->assertJsonPath('screenshot', null)->assertJsonPath('video', null)->assertJsonPath('status', 'done');
        $this->callOperation('GET', '/api/v1/feedbackReports/'.$old.'/screenshot', headers: $admin)->assertStatus(404);
        $this->assertTrue($log->has('info', 'Closed feedback reports\' files deleted'));
    }

    /**
     * How many files a report keeps.
     *
     * @param  string  $id  The report's public id.
     */
    private function filesOf(string $id): int
    {
        $files = $this->app->make(StoredFiles::class);
        $report = $this->record($id);

        return count($files->of(FeedbackFiles::SCREENSHOT, $report)) + count($files->of(FeedbackFiles::VIDEO, $report));
    }

    /**
     * Every item of the Feedback task list the caller lists, by its id.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function items(array $headers): array
    {
        $response = $this->callOperation('GET', '/api/v1/taskLists/feedback/tasks?limit=200', headers: $headers)->assertStatus(200);
        $this->assertRespondsAsDeclared($response);
        $items = [];
        foreach ((array) $response->json('items') as $item) {
            $item = (array) $item;
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * The headers of a person signed in with a second factor just proven, holding a role of this test's own that
     * sees people's names, the Feedback task list given to that role.
     *
     * @return array<string, string>
     */
    private function holder(): array
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->unknownId()->value, [Permission::MembersPersonView, Permission::SystemFeedbackReportView]));
        $person = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $settings = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::Feedback);
        $this->assertNotNull($declaration);
        $taskList = $settings->of($declaration);
        $this->assertNotInstanceOf(Refusal::class, $settings->change($taskList, [...array_map(fn (PublicId $id): ?Role => $this->app->make(RoleService::class)->find($id->value), $taskList->roleIds), $role], null));

        return $made['headers'];
    }
}
