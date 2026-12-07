<?php

/*
 * A queue becomes a task list and its item a task, by name alone (docs/design.md QUE-1 to QUE-4). Every
 * table, column, index, constraint and sequence of the part says so: `queues` to `task_lists`,
 * `queue_roles` to `task_list_roles`, `queue_shared_places` to `task_list_shared_places`,
 * `queue_item_assignments` to `task_assignments`, `queue_item_notes` to `task_notes`,
 * `queue_item_resolutions` to `task_resolutions` and the working table `queue_items_counted` to
 * `tasks_counted`; the column `queue_key` to `task_list_key` and `queue_id` to `task_list_id`.
 *
 * The names rows hold that the catalogues no longer know are rewritten, since nothing would read them
 * otherwise: the five permission keys a role, a certification or an integration key holds; the three
 * settings, their values carried; the three notices' keys, and `{queueName}` in a wording to
 * `{taskListName}`; the two scheduled jobs' keys; the board's report and its two columns, where a view, a
 * schedule, a run or an export names them; and the origins a counted task and a message keep, so a task
 * already posted to a place is not posted again. A daily summary already posted today may be posted once
 * more, since what keeps a message from being sent twice is a digest of its notice's key. A list's key, its
 * roles and its posting rows carry as they are.
 *
 * It refuses while the job queue holds any job, since a waiting job names classes the code no longer has.
 * It empties the kept answers of idempotent calls and Laravel's cache, which hold the old names. Audit
 * entries keep the names they were written with. It names the old names as plain strings and uses no
 * class of the code.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The tables, old name to new. */
    private const array TABLES = [
        'queues' => 'task_lists',
        'queue_roles' => 'task_list_roles',
        'queue_shared_places' => 'task_list_shared_places',
        'queue_item_assignments' => 'task_assignments',
        'queue_item_notes' => 'task_notes',
        'queue_item_resolutions' => 'task_resolutions',
        'queue_items_counted' => 'tasks_counted',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'task_lists' => ['queue_key' => 'task_list_key'],
        'task_list_roles' => ['queue_id' => 'task_list_id'],
        'task_list_shared_places' => ['queue_id' => 'task_list_id'],
        'task_assignments' => ['queue_key' => 'task_list_key'],
        'task_notes' => ['queue_key' => 'task_list_key'],
        'task_resolutions' => ['queue_key' => 'task_list_key'],
        'tasks_counted' => ['queue_key' => 'task_list_key'],
    ];

    /** The stems in the names of an index, a constraint or a sequence, most specific first. */
    private const array STEMS = [
        'queue_items_counted' => 'tasks_counted',
        'queue_item_assignments' => 'task_assignments',
        'queue_item_notes' => 'task_notes',
        'queue_item_resolutions' => 'task_resolutions',
        'queue_shared_places' => 'task_list_shared_places',
        'queue_roles' => 'task_list_roles',
        'queue_key' => 'task_list_key',
        'queue_id' => 'task_list_id',
        'queues' => 'task_lists',
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'system.queue.view' => 'system.taskList.view',
        'system.queue.edit' => 'system.taskList.edit',
        'system.queueItem.mine.view' => 'system.task.mine.view',
        'system.queueItem.mine.edit' => 'system.task.mine.edit',
        'system.queueItem.mine.resolve' => 'system.task.mine.resolve',
    ];

    /** The settings, old name to new. */
    private const array SETTINGS = [
        'queuesSystemFaultHours' => 'tasksSystemFaultHours',
        'queuePostsPerRunPerPlace' => 'taskListPostsPerRunPerPlace',
        'boardSummaryQueueWaitDays' => 'boardSummaryTaskListWaitDays',
    ];

    /** The notices' keys, old to new. */
    private const array NOTICES = [
        'queues.dailySummary' => 'tasks.dailySummary',
        'queues.newItem' => 'tasks.newTask',
        'queues.moreItems' => 'tasks.moreTasks',
    ];

    /** The tables that keep a notice's key. */
    private const array NOTICE_TABLES = ['messages', 'notification_wordings', 'notification_preferences', 'notification_shared_places', 'imported_member_notices'];

    /** The scheduled jobs' keys, old to new. */
    private const array JOBS = [
        'queues.postNewItems' => 'tasks.postNewTasks',
        'queues.postSummaries' => 'tasks.postSummaries',
    ];

    /** The report's key, old to new. */
    private const array REPORTS = ['queuesWaiting' => 'taskListsWaiting'];

    /** The report's columns, old key to new. */
    private const array REPORT_COLUMNS = ['queue' => 'taskList', 'items' => 'tasks'];

    /** The tables that keep a report's key. */
    private const array REPORT_TABLES = ['saved_views', 'report_schedules', 'report_runs', 'exports'];

    /** The tables that keep a report's grouping and sort by a column's key. */
    private const array COLUMN_TABLES = ['saved_views', 'report_schedules', 'report_runs'];

    /** The beginnings of an origin a counted task or a message keeps, old to new, most specific first. */
    private const array ORIGINS = [
        'queueItemsMore.' => 'tasksMore.',
        'queueSummary.' => 'taskListSummary.',
        'queueItem.' => 'task.',
    ];

    /**
     * Refuse while a job waits, rename the tables and what they hold, then rewrite the names held in rows.
     *
     * @throws RuntimeException While the job queue holds a job.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar('SELECT count(*) FROM jobs');
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) under the old names, which no code after this migration can work. Let the workers empty the job queue on the code before it, then upgrade again.");
        }
        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
            }
        }
        $this->renameIndexesAndConstraints(array_values(self::TABLES));

        foreach (self::PERMISSIONS as $old => $new) {
            DB::update('UPDATE role_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE certification_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            // An integration key holds its permissions as a list of keys.
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
        foreach (self::SETTINGS as $old => $new) {
            DB::update('UPDATE settings SET name = ? WHERE name = ?', [$new, $old]);
        }
        foreach (self::NOTICES as $old => $new) {
            foreach (self::NOTICE_TABLES as $table) {
                DB::update("UPDATE {$table} SET notification_key = ? WHERE notification_key = ?", [$new, $old]);
            }
        }
        // An organization's own wording of the three notices names the list by its new placeholder.
        DB::update("UPDATE notification_wordings SET body = replace(body, '{queueName}', '{taskListName}') WHERE body LIKE '%{queueName}%'");
        DB::update("UPDATE notification_wordings SET subject = replace(subject, '{queueName}', '{taskListName}') WHERE subject LIKE '%{queueName}%'");
        foreach (self::JOBS as $old => $new) {
            DB::update('UPDATE scheduled_jobs SET job = ? WHERE job = ?', [$new, $old]);
            DB::update('UPDATE scheduler_runs SET job = ? WHERE job = ?', [$new, $old]);
        }
        foreach (self::REPORTS as $old => $new) {
            foreach (self::REPORT_TABLES as $table) {
                DB::update("UPDATE {$table} SET report_key = ? WHERE report_key = ?", [$new, $old]);
            }
            foreach (self::REPORT_COLUMNS as $oldColumn => $newColumn) {
                foreach (self::COLUMN_TABLES as $table) {
                    DB::update("UPDATE {$table} SET group_by = ? WHERE group_by = ? AND report_key = ?", [$newColumn, $oldColumn, $new]);
                    DB::update("UPDATE {$table} SET sort = regexp_replace(sort, ?, ?) WHERE report_key = ? AND sort ~ ?", ['^(-?)'.$oldColumn.'$', '\1'.$newColumn, $new, '^-?'.$oldColumn.'$']);
                }
                DB::update('UPDATE report_runs SET result = replace(result::text, ?, ?)::jsonb WHERE report_key = ? AND result::text LIKE ?', ['"'.$oldColumn.'"', '"'.$newColumn.'"', $new, '%"'.$oldColumn.'"%']);
            }
        }
        foreach (self::ORIGINS as $old => $new) {
            foreach (['item_origin', 'line_origin'] as $column) {
                DB::update("UPDATE tasks_counted SET {$column} = ? || substr({$column}, ?) WHERE starts_with({$column}, ?)", [$new, strlen($old) + 1, $old]);
            }
            DB::update('UPDATE messages SET origin = ? || substr(origin, ?) WHERE starts_with(origin, ?)', [$new, strlen($old) + 1, $old]);
        }
        DB::statement('DELETE FROM idempotency_keys');
        DB::statement('DELETE FROM cache');
    }

    /**
     * Rename each constraint, then each index and sequence left, of the tables named, whose name holds an
     * old stem. A constraint's index takes its constraint's new name.
     *
     * @param  list<string>  $tables  The tables, by their new names.
     */
    private function renameIndexesAndConstraints(array $tables): void
    {
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => str_replace(array_keys(self::STEMS), array_values(self::STEMS), $name);

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list}) AND conname LIKE '%queue%'") as $row) {
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$rename($row->conname)}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list}) AND indexname LIKE '%queue%'") as $row) {
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$rename($row->indexname)}");
        }
        foreach (DB::select("SELECT sequencename FROM pg_sequences WHERE schemaname = current_schema() AND sequencename LIKE 'queue%'") as $row) {
            DB::statement("ALTER SEQUENCE {$row->sequencename} RENAME TO {$rename($row->sequencename)}");
        }
    }
};
