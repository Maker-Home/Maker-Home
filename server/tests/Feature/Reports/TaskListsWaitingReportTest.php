<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Support\Reports\ReportsSettings;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;

/**
 * The task lists waiting too long (docs/design.md REP-4, REP-5, P6), run through the engine as a client runs
 * it, as the task lists stand when it is run: an item whose fact has held longer than the setting's days is
 * counted, and a newer one is not; the setting is at least a day. The items are those of the guardian
 * missing task list, of young members of the test's own, made far enough ahead of every other test's that
 * the two settings it compares tell only its own items apart.
 */
final class TaskListsWaitingReportTest extends ReportsTestCase
{
    public function test_an_item_waiting_longer_than_the_setting_is_counted_and_a_newer_one_is_not(): void
    {
        $this->travelTo(CarbonImmutable::now()->addDays(3000));
        $this->minorWithoutGuardian();
        $this->travel(3)->days();
        $this->minorWithoutGuardian();
        $admin = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemTaskListEdit, Permission::SystemTaskListView]);

        $this->settings->set(ReportsSettings::TASK_LIST_WAIT_DAYS, 2);
        $older = $this->waitingIn('Guardian missing', $admin);
        $this->settings->set(ReportsSettings::TASK_LIST_WAIT_DAYS, 4);
        $neither = $this->waitingIn('Guardian missing', $admin);

        $this->assertSame(1, $older - $neither, 'Every other item is older than both: the one made three days ago has waited longer than two days and not four, and the one made now neither.');
    }

    public function test_the_setting_is_at_least_one_day(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertSame('At least 1 day.', $checks->problem(ReportsSettings::TASK_LIST_WAIT_DAYS, 0));
        $this->assertNull($checks->problem(ReportsSettings::TASK_LIST_WAIT_DAYS, 1));
    }

    /**
     * A young member with no guardian on record, made now: an item of the guardian missing task list.
     */
    private function minorWithoutGuardian(): void
    {
        $this->fixture->inGoodStanding(null, $this->people->person(12));
    }

    /**
     * How many items of a task list the report counts as waiting too long, run now; 0 for a task list it gives no
     * row.
     *
     * @param  string  $taskList  The task list's name.
     * @param  array<string, string>  $headers  Who runs it.
     */
    private function waitingIn(string $taskList, array $headers): int
    {
        $response = $this->callOperation('POST', '/api/v1/reports/taskListsWaiting/runs', [], $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));
        foreach ((array) $response->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if ($cells['taskList'] === $taskList) {
                $this->assertIsString($cells['waitingSince']);

                return (int) $cells['tasks'];
            }
        }

        return 0;
    }
}
