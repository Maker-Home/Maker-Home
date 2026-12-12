<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Notifications\Channel;
use App\Enums\Tasks\PostingMode;
use App\Models\Integrations\PluginRecord;
use App\Models\Permissions\Role;
use App\Models\Tasks\TaskList;
use App\Models\Tasks\TaskListDestination;
use App\Models\Tasks\TaskListRole;
use App\Services\Notifications\MessageTransports;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Notifications\TransportDestination;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TaskListPosting;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * What is set on each task list (docs/design.md QUE-3, QUE-4, D155): the roles it is given to and where it
 * posts. The one place those records are read and written.
 *
 * Which roles work a task list is data on the task list, never on the role: a role says nothing about task lists
 * (PRM-3). A retired role gives nothing and is not listed. A task list declared after the starting task lists
 * were made has no record until a person sets something on it, and until then is given to no role and
 * posts as its starting mode says; {@see makeStarting()} makes a record for every declared task list that has none, the
 * security events task list posting each task to the alert destination and every other posting nothing.
 *
 * {@see eachItemDestinations()} is the one answer to where a task list posts each new task. A change that makes a
 * destination begin to be posted each task records the tasks then waiting as told there, in the change's own
 * transaction, so the destination is posted what comes after and not the whole backlog; nothing is inferred
 * from when the task list was last changed ({@see CountedTasks}).
 */
final readonly class TaskListSettings
{
    /** The lock two processes making the starting task lists meet at. */
    private const string STARTING_LOCK = 'tasks.starting';

    /** How long making the starting task lists waits for another process doing it, in seconds. */
    private const float STARTING_LOCK_WAIT_SECONDS = 30.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  TaskListDeclarations  $declarations  The declared task lists.
     * @param  RoleGrantReader  $roles  Which roles are in use.
     * @param  MessageTransports  $transports  The transports a destination may be at.
     * @param  NamedLock  $locks  Keeps two processes making the starting task lists apart.
     * @param  LoggerInterface  $log  Names a starting role that is not found.
     * @param  SettingsReader  $readSettings  The alert destination.
     * @param  Tasks  $items  The tasks waiting when a destination begins to be posted each task.
     * @param  CountedTasks  $counted  Records them as told.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TaskListDeclarations $declarations,
        private RoleGrantReader $roles,
        private MessageTransports $transports,
        private NamedLock $locks,
        private LoggerInterface $log,
        private SettingsReader $readSettings,
        private Tasks $items,
        private CountedTasks $counted,
    ) {}

    /**
     * Where a task list posts each new task: the destinations set on it while it posts each task; the alert destination
     * the system settings name while it posts to the alert destination; otherwise nowhere.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @return list<TransportDestination>
     */
    public function eachItemDestinations(TaskListInPath $taskList): array
    {
        return match ($taskList->posting->mode) {
            PostingMode::EachItem => $taskList->posting->destinations,
            PostingMode::AlertDestination => $this->alertDestination(),
            PostingMode::None, PostingMode::DailySummary => [],
        };
    }

    /**
     * The alert destination the system settings name, while both its transport and its name are set.
     *
     * @return list<TransportDestination>
     */
    private function alertDestination(): array
    {
        $transport = PublicId::fromText($this->readSettings->text(SystemSettings::ALERT_TRANSPORT));
        $destination = trim($this->readSettings->text(SystemSettings::ALERT_DESTINATION));

        return $transport instanceof PublicId && $destination !== '' ? [new TransportDestination($transport, $destination)] : [];
    }

    /**
     * Every declared task list with what is set on it, in the catalogue's order.
     *
     * @return list<TaskListInPath>
     */
    public function all(): array
    {
        return array_map($this->of(...), $this->declarations->all());
    }

    /**
     * One declared task list with what is set on it.
     *
     * @param  TaskListDeclaration  $declaration  The task list.
     *
     * @throws \LogicException When a destination's transport has no public id, which only a broken row can be.
     */
    public function of(TaskListDeclaration $declaration): TaskListInPath
    {
        $record = TaskList::query()->where('task_list_key', $declaration->key->value)->first();
        if ($record === null) {
            return new TaskListInPath($declaration, null, [], [], new TaskListPosting(self::startingMode($declaration), []));
        }
        $roles = $this->roles->inUse()
            ->whereIn('id', TaskListRole::query()->where('task_list_id', $record->id)->select('role_id'))
            ->orderBy('id')->get(['id', 'public_id']);
        $roleKeys = [];
        $roleIds = [];
        foreach ($roles as $role) {
            $roleKeys[] = $role->id;
            $roleIds[] = $role->publicId();
        }
        $rows = TaskListDestination::query()->where('task_list_id', $record->id)->orderBy('id')->get();
        $pluginIds = PluginRecord::query()->whereKey($rows->pluck('plugin_id')->all())->pluck('public_id', 'id')->all();
        $destinations = [];
        foreach ($rows as $row) {
            $pluginId = PublicId::fromText((string) ($pluginIds[$row->plugin_id] ?? ''));
            if (! $pluginId instanceof PublicId) {
                throw new \LogicException('A task list\'s destination names its transport.');
            }
            $destinations[] = new TransportDestination($pluginId, $row->destination);
        }

        return new TaskListInPath($declaration, $record, $roleKeys, $roleIds, new TaskListPosting($record->posting_mode, $destinations));
    }

    /**
     * The names of the task lists that post to a destination at a transport: what would stop being posted if
     * it took on no new work (INT-15, R213). A task list that posts nothing does not count.
     *
     * @param  int  $pluginRecordId  The transport's record.
     * @return list<string> In the catalogue's order.
     */
    public function postingAt(int $pluginRecordId): array
    {
        $keys = TaskList::query()->whereIn('posting_mode', [PostingMode::DailySummary->value, PostingMode::EachItem->value])
            ->whereIn('id', TaskListDestination::query()->where('plugin_id', $pluginRecordId)->select('task_list_id'))
            ->toBase()->pluck('task_list_key')->all();
        $names = [];
        foreach ($this->declarations->all() as $declaration) {
            if (in_array($declaration->key->value, $keys, true)) {
                $names[] = $declaration->name;
            }
        }

        return $names;
    }

    /**
     * Change what is sent and leave the rest: the roles, whole, and where it posts, whole. Inside a
     * transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  ?list<?Role>  $roles  The roles it is given to, as the step that resolves a call's ids found
     *                               them, null in place of an id that named none; null to leave them.
     * @param  ?TaskListPosting  $posting  Where it posts; null to leave it.
     * @return TaskListInPath|Refusal The task list as it now is; a refusal with code `unknownReference` for a
     *                                role that is not in use, or a destination at no installed transport
     *                                that posts to one.
     */
    public function change(TaskListInPath $taskList, ?array $roles, ?TaskListPosting $posting): TaskListInPath|Refusal
    {
        $roleKeys = [];
        foreach ($roles ?? [] as $index => $role) {
            if ($role === null || $role->retired_at !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the roles is not a role in use.', 'Each role id names a role that is in use.', ["roleIds.{$index}" => 'No role in use has this id.']);
            }
            $roleKeys[$role->id] = $role->id;
        }
        $destinationRows = [];
        foreach ($posting === null ? [] : $posting->destinations as $index => $destination) {
            $plugin = $this->transports->installed($destination->pluginId);
            if ($plugin?->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the destinations is at no transport that can post to it.', 'Each destination names an installed message transport that declares it carries chat to a destination.', ["posting.destinations.{$index}.pluginId" => 'No such transport posts to a destination.']);
            }
            $destinationRows[] = ['plugin_id' => $plugin->recordId, 'destination' => $destination->destination];
        }

        $this->connections->connection()->transaction(function () use ($taskList, $roles, $roleKeys, $posting, $destinationRows): void {
            $record = $this->recordFor($taskList->declaration, $posting->mode ?? self::startingMode($taskList->declaration));
            $before = $this->eachItemDestinations($this->of($taskList->declaration));
            if ($posting !== null && $record->posting_mode !== $posting->mode) {
                $record->posting_mode = $posting->mode;
                $record->save();
            }
            if ($roles !== null) {
                $this->replaceRoles($record, array_values($roleKeys));
            }
            if ($posting !== null) {
                $this->replaceDestinations($record, $destinationRows);
                $this->countWaitingAtNewDestinations($this->of($taskList->declaration), $before);
            }
        });

        return $this->of($taskList->declaration);
    }

    /**
     * Record the tasks waiting now as told at each destination the task list has just begun to post each task to.
     *
     * @param  TaskListInPath  $taskList  The task list as it now is.
     * @param  list<TransportDestination>  $before  Where it posted each task before the change.
     */
    private function countWaitingAtNewDestinations(TaskListInPath $taskList, array $before): void
    {
        $known = array_map(static fn (TransportDestination $destination): string => $destination->pluginId->value."\n".$destination->destination, $before);
        $origins = null;
        foreach ($this->eachItemDestinations($taskList) as $destination) {
            if (in_array($destination->pluginId->value."\n".$destination->destination, $known, true)) {
                continue;
            }
            $origins ??= array_map(static fn (TaskDetails $detail): string => CountedTasks::itemOrigin($taskList->declaration->key, $detail), $this->items->getDetails($taskList));
            $this->counted->record($taskList->declaration->key, $destination, $origins, null);
        }
    }

    /**
     * The mode a task list's record starts with: the security events task list posts each task to the alert
     * destination, so a host installed as written hears of them (SEC-28, LOG-5); every other task list posts nothing.
     *
     * @param  TaskListDeclaration  $declaration  The task list.
     */
    private static function startingMode(TaskListDeclaration $declaration): PostingMode
    {
        return $declaration->key === TaskListKey::SecurityEvents ? PostingMode::AlertDestination : PostingMode::None;
    }

    /**
     * Make a record for every declared task list that has none, given to the starting roles it names that
     * are in use. Inside a transaction, with somebody known to be acting; a task list that has a record is
     * left as people set it, so running this again changes nothing, and two processes doing it at once
     * meet at one lock, so the second finds the first's records.
     *
     * A starting role is found by the key it was made with (R108), never by the name it carries now: a
     * role renamed since is still found, a retired one gives nothing, and a role an admin made with that
     * name is not it. A starting role that is not found is named in the log.
     *
     * @return int How many records were made.
     *
     * @throws \RuntimeException When another process holds the lock past the wait.
     */
    public function makeStarting(): int
    {
        return $this->connections->connection()->transaction(function (): int {
            if (! $this->locks->acquireForTransaction(self::STARTING_LOCK, self::STARTING_LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another process making the starting task lists held the lock past the wait.');
            }
            $made = 0;
            foreach ($this->declarations->all() as $declaration) {
                if (TaskList::query()->where('task_list_key', $declaration->key->value)->exists()) {
                    continue;
                }
                $record = $this->recordFor($declaration, self::startingMode($declaration));
                $this->replaceRoles($record, $this->startingRoleKeys($declaration));
                $made++;
            }

            return $made;
        });
    }

    /**
     * The row keys of the starting roles a task list names, found by their keys among the roles in use.
     *
     * @param  TaskListDeclaration  $declaration  The task list.
     * @return list<int>
     */
    private function startingRoleKeys(TaskListDeclaration $declaration): array
    {
        $found = [];
        foreach ($declaration->startingRoles as $name) {
            $key = StartingRoles::keyOf($name);
            $role = $key === null ? null : $this->roles->inUse()->where('starting_key', $key)->first();
            if (! $role instanceof Role) {
                $this->log->warning('A task list\'s starting role was not found among the roles in use; the list is given to no role for it', ['taskListKey' => $declaration->key->value, 'startingRole' => $name]);

                continue;
            }
            $found[$role->id] = $role->id;
        }
        ksort($found);

        return array_values($found);
    }

    /**
     * Hold a task list's record until the transaction ends, as a change of its settings holds it, and give the
     * task list as it then stands: for the check of a change's `If-Match`, which compares the task list it builds
     * from what is held. A task list with no record yet holds nothing, and is given as declared.
     *
     * @param  TaskListDeclaration  $declaration  The task list.
     */
    public function lock(TaskListDeclaration $declaration): TaskListInPath
    {
        TaskList::query()->where('task_list_key', $declaration->key->value)->lockForUpdate()->first();

        return $this->of($declaration);
    }

    /**
     * The task list's record, made with a mode when it has none.
     *
     * @param  TaskListDeclaration  $declaration  The task list.
     * @param  PostingMode  $mode  The mode a new record starts with.
     */
    private function recordFor(TaskListDeclaration $declaration, PostingMode $mode): TaskList
    {
        $record = TaskList::query()->where('task_list_key', $declaration->key->value)->lockForUpdate()->first();
        if ($record instanceof TaskList) {
            return $record;
        }
        $record = new TaskList(['task_list_key' => $declaration->key, 'posting_mode' => $mode]);
        $record->save();

        return $record;
    }

    /**
     * Give the task list exactly these roles: rows for the new ones are made and rows for the others removed.
     *
     * @param  TaskList  $record  The task list's record.
     * @param  list<int>  $roleKeys  The roles' row keys.
     */
    private function replaceRoles(TaskList $record, array $roleKeys): void
    {
        $kept = [];
        foreach (TaskListRole::query()->where('task_list_id', $record->id)->orderBy('id')->get() as $row) {
            if (in_array($row->role_id, $roleKeys, true)) {
                $kept[] = $row->role_id;
            } else {
                $row->delete();
            }
        }
        foreach ($roleKeys as $roleKey) {
            if (! in_array($roleKey, $kept, true)) {
                new TaskListRole(['task_list_id' => $record->id, 'role_id' => $roleKey])->save();
            }
        }
    }

    /**
     * Put exactly these destinations on the task list, in this order; nothing is written when they are the
     * ones it has.
     *
     * @param  TaskList  $record  The task list's record.
     * @param  list<array{plugin_id: int, destination: string}>  $destinationRows  The destinations.
     */
    private function replaceDestinations(TaskList $record, array $destinationRows): void
    {
        $rows = TaskListDestination::query()->where('task_list_id', $record->id)->orderBy('id')->get();
        $stored = array_values(array_map(static fn (TaskListDestination $row): array => ['plugin_id' => $row->plugin_id, 'destination' => $row->destination], $rows->all()));
        if ($stored === $destinationRows) {
            return;
        }
        foreach ($rows as $row) {
            $row->delete();
        }
        foreach ($destinationRows as $destinationRow) {
            new TaskListDestination(['task_list_id' => $record->id, ...$destinationRow])->save();
        }
    }
}
