<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Enums\Queues\PostingMode;
use App\Models\Integrations\PluginRecord;
use App\Models\Permissions\Role;
use App\Models\Queues\Queue;
use App\Models\Queues\QueueRole;
use App\Models\Queues\QueueSharedPlace;
use App\Services\Notifications\MessageTransports;
use App\Services\Permissions\RoleHoldings;
use App\Support\Notifications\SharedPlace;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicId;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueuePosting;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * What is set on each queue (docs/design.md QUE-3, QUE-4, D155): the roles it is given to and where it
 * posts. The one place those records are read and written.
 *
 * Which roles work a queue is data on the queue, never on the role: a role says nothing about queues
 * (PRM-3). A retired role gives nothing and is not listed. A queue declared after the starting queues
 * were made has no record until a person sets something on it, and until then is given to no role and
 * posts as its starting mode says; {@see makeStarting()} makes a record for every declared queue that has none, the
 * security events queue posting each item to the alert place and every other posting nothing.
 *
 * {@see eachItemPlaces()} is the one answer to where a queue posts each new item. A change that makes a
 * place begin to be posted each item records the items then waiting as told there, in the change's own
 * transaction, so the place is posted what comes after and not the whole backlog; nothing is inferred
 * from when the queue was last changed ({@see CountedQueueItems}).
 */
final readonly class QueueSettings
{
    /** The lock two processes making the starting queues meet at. */
    private const string STARTING_LOCK = 'queues.starting';

    /** How long making the starting queues waits for another process doing it, in seconds. */
    private const float STARTING_LOCK_WAIT_SECONDS = 30.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  QueueDeclarations  $declarations  The declared queues.
     * @param  RoleHoldings  $roles  Which roles are in use.
     * @param  MessageTransports  $transports  The transports a shared place may be at.
     * @param  NamedLock  $locks  Keeps two processes making the starting queues apart.
     * @param  LoggerInterface  $log  Names a starting role that is not found.
     * @param  SettingsReader  $readSettings  The alert place.
     * @param  QueueItems  $items  The items waiting when a place begins to be posted each item.
     * @param  CountedQueueItems  $counted  Records them as told.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private QueueDeclarations $declarations,
        private RoleHoldings $roles,
        private MessageTransports $transports,
        private NamedLock $locks,
        private LoggerInterface $log,
        private SettingsReader $readSettings,
        private QueueItems $items,
        private CountedQueueItems $counted,
    ) {}

    /**
     * Where a queue posts each new item: the places set on it while it posts each item; the alert place
     * the system settings name while it posts to the alert place; otherwise nowhere.
     *
     * @param  QueueInPath  $queue  The queue.
     * @return list<SharedPlace>
     */
    public function eachItemPlaces(QueueInPath $queue): array
    {
        return match ($queue->posting->mode) {
            PostingMode::EachItem => $queue->posting->places,
            PostingMode::AlertPlace => $this->alertPlace(),
            PostingMode::None, PostingMode::DailySummary => [],
        };
    }

    /**
     * The alert place the system settings name, while both its transport and its name are set.
     *
     * @return list<SharedPlace>
     */
    private function alertPlace(): array
    {
        $transport = PublicId::fromText($this->readSettings->text(SystemSettings::ALERT_TRANSPORT));
        $place = trim($this->readSettings->text(SystemSettings::ALERT_PLACE));

        return $transport instanceof PublicId && $place !== '' ? [new SharedPlace($transport, $place)] : [];
    }

    /**
     * Every declared queue with what is set on it, in the catalogue's order.
     *
     * @return list<QueueInPath>
     */
    public function all(): array
    {
        return array_map($this->of(...), $this->declarations->all());
    }

    /**
     * One declared queue with what is set on it.
     *
     * @param  QueueDeclaration  $declaration  The queue.
     *
     * @throws \LogicException When a shared place's transport has no public id, which only a broken row can be.
     */
    public function of(QueueDeclaration $declaration): QueueInPath
    {
        $record = Queue::query()->where('queue_key', $declaration->key->value)->first();
        if ($record === null) {
            return new QueueInPath($declaration, null, [], [], new QueuePosting(self::startingMode($declaration), []));
        }
        $roles = $this->roles->inUse()
            ->whereIn('id', QueueRole::query()->where('queue_id', $record->id)->select('role_id'))
            ->orderBy('id')->get(['id', 'public_id']);
        $roleKeys = [];
        $roleIds = [];
        foreach ($roles as $role) {
            $roleKeys[] = $role->id;
            $roleIds[] = $role->publicId();
        }
        $rows = QueueSharedPlace::query()->where('queue_id', $record->id)->orderBy('id')->get();
        $pluginIds = PluginRecord::query()->whereKey($rows->pluck('plugin_id')->all())->pluck('public_id', 'id')->all();
        $places = [];
        foreach ($rows as $row) {
            $pluginId = PublicId::fromText((string) ($pluginIds[$row->plugin_id] ?? ''));
            if (! $pluginId instanceof PublicId) {
                throw new \LogicException('A queue\'s shared place names its transport.');
            }
            $places[] = new SharedPlace($pluginId, $row->place);
        }

        return new QueueInPath($declaration, $record, $roleKeys, $roleIds, new QueuePosting($record->posting_mode, $places));
    }

    /**
     * The names of the queues that post to a shared place at a transport: what would stop being posted if
     * it took on no new work (INT-15, R213). A queue that posts nothing does not count.
     *
     * @param  int  $pluginRecordId  The transport's record.
     * @return list<string> In the catalogue's order.
     */
    public function postingAt(int $pluginRecordId): array
    {
        $keys = Queue::query()->whereIn('posting_mode', [PostingMode::DailySummary->value, PostingMode::EachItem->value])
            ->whereIn('id', QueueSharedPlace::query()->where('plugin_id', $pluginRecordId)->select('queue_id'))
            ->toBase()->pluck('queue_key')->all();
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
     * @param  QueueInPath  $queue  The queue.
     * @param  ?list<?Role>  $roles  The roles it is given to, as the step that resolves a call's ids found
     *                               them, null in place of an id that named none; null to leave them.
     * @param  ?QueuePosting  $posting  Where it posts; null to leave it.
     * @return QueueInPath|Refusal The queue as it now is; a refusal with code `unknownReference` for a
     *                             role that is not in use, or a shared place at no installed transport
     *                             that posts to one.
     */
    public function change(QueueInPath $queue, ?array $roles, ?QueuePosting $posting): QueueInPath|Refusal
    {
        $roleKeys = [];
        foreach ($roles ?? [] as $index => $role) {
            if ($role === null || $role->retired_at !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the roles is not a role in use.', 'Each role id names a role that is in use.', ["roleIds.{$index}" => 'No role in use has this id.']);
            }
            $roleKeys[$role->id] = $role->id;
        }
        $placeRows = [];
        foreach ($posting === null ? [] : $posting->places as $index => $place) {
            $plugin = $this->transports->installed($place->pluginId);
            if ($plugin?->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the shared places is at no transport that can post to it.', 'Each shared place names an installed message transport that declares it carries chat to a shared place.', ["posting.sharedPlaces.{$index}.pluginId" => 'No such transport posts to a shared place.']);
            }
            $placeRows[] = ['plugin_id' => $plugin->recordId, 'place' => $place->place];
        }

        $this->connections->connection()->transaction(function () use ($queue, $roles, $roleKeys, $posting, $placeRows): void {
            $record = $this->recordFor($queue->declaration, $posting->mode ?? self::startingMode($queue->declaration));
            $before = $this->eachItemPlaces($this->of($queue->declaration));
            if ($posting !== null && $record->posting_mode !== $posting->mode) {
                $record->posting_mode = $posting->mode;
                $record->save();
            }
            if ($roles !== null) {
                $this->replaceRoles($record, array_values($roleKeys));
            }
            if ($posting !== null) {
                $this->replacePlaces($record, $placeRows);
                $this->countWaitingAtNewPlaces($this->of($queue->declaration), $before);
            }
        });

        return $this->of($queue->declaration);
    }

    /**
     * Record the items waiting now as told at each place the queue has just begun to post each item to.
     *
     * @param  QueueInPath  $queue  The queue as it now is.
     * @param  list<SharedPlace>  $before  Where it posted each item before the change.
     */
    private function countWaitingAtNewPlaces(QueueInPath $queue, array $before): void
    {
        $known = array_map(static fn (SharedPlace $place): string => $place->pluginId->value."\n".$place->place, $before);
        $origins = null;
        foreach ($this->eachItemPlaces($queue) as $place) {
            if (in_array($place->pluginId->value."\n".$place->place, $known, true)) {
                continue;
            }
            $origins ??= array_map(static fn (QueueFact $fact): string => CountedQueueItems::itemOrigin($queue->declaration->key, $fact), $this->items->facts($queue));
            $this->counted->record($queue->declaration->key, $place, $origins, null);
        }
    }

    /**
     * The mode a queue's record starts with: the security events queue posts each item to the alert
     * place, so a host installed as written hears of them (SEC-28, LOG-5); every other queue posts nothing.
     *
     * @param  QueueDeclaration  $declaration  The queue.
     */
    private static function startingMode(QueueDeclaration $declaration): PostingMode
    {
        return $declaration->key === QueueKey::SecurityEvents ? PostingMode::AlertPlace : PostingMode::None;
    }

    /**
     * Make a record for every declared queue that has none, given to the starting roles it names that
     * are in use. Inside a transaction, with somebody known to be acting; a queue that has a record is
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
            if (! $this->locks->takeForTransaction(self::STARTING_LOCK, self::STARTING_LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another process making the starting queues held the lock past the wait.');
            }
            $made = 0;
            foreach ($this->declarations->all() as $declaration) {
                if (Queue::query()->where('queue_key', $declaration->key->value)->exists()) {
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
     * The row keys of the starting roles a queue names, found by their keys among the roles in use.
     *
     * @param  QueueDeclaration  $declaration  The queue.
     * @return list<int>
     */
    private function startingRoleKeys(QueueDeclaration $declaration): array
    {
        $found = [];
        foreach ($declaration->startingRoles as $name) {
            $key = StartingRoles::keyOf($name);
            $role = $key === null ? null : $this->roles->inUse()->where('starting_key', $key)->first();
            if (! $role instanceof Role) {
                $this->log->warning('A queue\'s starting role was not found among the roles in use; the queue is given to no role for it', ['queueKey' => $declaration->key->value, 'startingRole' => $name]);

                continue;
            }
            $found[$role->id] = $role->id;
        }
        ksort($found);

        return array_values($found);
    }

    /**
     * Hold a queue's record until the transaction ends, as a change of its settings holds it, and give the
     * queue as it then stands: for the check of a change's `If-Match`, which compares the queue it builds
     * from what is held. A queue with no record yet holds nothing, and is given as declared.
     *
     * @param  QueueDeclaration  $declaration  The queue.
     */
    public function lock(QueueDeclaration $declaration): QueueInPath
    {
        Queue::query()->where('queue_key', $declaration->key->value)->lockForUpdate()->first();

        return $this->of($declaration);
    }

    /**
     * The queue's record, made with a mode when it has none.
     *
     * @param  QueueDeclaration  $declaration  The queue.
     * @param  PostingMode  $mode  The mode a new record starts with.
     */
    private function recordFor(QueueDeclaration $declaration, PostingMode $mode): Queue
    {
        $record = Queue::query()->where('queue_key', $declaration->key->value)->lockForUpdate()->first();
        if ($record instanceof Queue) {
            return $record;
        }
        $record = new Queue(['queue_key' => $declaration->key, 'posting_mode' => $mode]);
        $record->save();

        return $record;
    }

    /**
     * Give the queue exactly these roles: rows for the new ones are made and rows for the others removed.
     *
     * @param  Queue  $record  The queue's record.
     * @param  list<int>  $roleKeys  The roles' row keys.
     */
    private function replaceRoles(Queue $record, array $roleKeys): void
    {
        $kept = [];
        foreach (QueueRole::query()->where('queue_id', $record->id)->orderBy('id')->get() as $row) {
            if (in_array($row->role_id, $roleKeys, true)) {
                $kept[] = $row->role_id;
            } else {
                $row->delete();
            }
        }
        foreach ($roleKeys as $roleKey) {
            if (! in_array($roleKey, $kept, true)) {
                new QueueRole(['queue_id' => $record->id, 'role_id' => $roleKey])->save();
            }
        }
    }

    /**
     * Put exactly these shared places on the queue, in this order; nothing is written when they are the
     * ones it has.
     *
     * @param  Queue  $record  The queue's record.
     * @param  list<array{plugin_id: int, place: string}>  $placeRows  The places.
     */
    private function replacePlaces(Queue $record, array $placeRows): void
    {
        $rows = QueueSharedPlace::query()->where('queue_id', $record->id)->orderBy('id')->get();
        $stored = array_values(array_map(static fn (QueueSharedPlace $row): array => ['plugin_id' => $row->plugin_id, 'place' => $row->place], $rows->all()));
        if ($stored === $placeRows) {
            return;
        }
        foreach ($rows as $row) {
            $row->delete();
        }
        foreach ($placeRows as $placeRow) {
            new QueueSharedPlace(['queue_id' => $record->id, ...$placeRow])->save();
        }
    }
}
