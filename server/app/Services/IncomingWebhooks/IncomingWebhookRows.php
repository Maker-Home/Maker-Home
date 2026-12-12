<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\IncomingWebhooks\WebhookEventIds;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Integrations\RollbackProofWrites;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The webhook queue's rows (docs/design.md OPS-13, D164): the one place the working table
 * `incoming_webhooks` is written and read.
 *
 * A row's id is the order its call arrived in, and the calls about one record of one plugin are worked
 * in that order. A call refused at the door is kept through the rollback of the operation that refused
 * it. A failed row holds the later rows of its record; a refused one holds nothing.
 *
 * Of a call's body only what its receiver keeps is stored ({@see WebhookReceiver::redact()}), encrypted
 * under the master key for this purpose alone ({@see purpose()}), and its size as it arrived. A refused
 * call keeps nothing of its body, whether it was refused at the door or when its sender was asked. The
 * record a call is about is stored by a keyed digest of the plugin's key for it, under a secret that
 * outlives the master key ({@see recordKeyOf()}), never the key itself, which can be a token; a call given a record of its own
 * when it is replayed is named by its own id. A proven call keeps the sender's own id for it where its
 * plugin reads one, unique for the plugin, so a second arrival of it is known; while the migration of
 * that column is pending, nothing of it is written or read ({@see WebhookEventIds}). A list reads no body
 * and no headers: only one call read, and the worker, read them.
 *
 * Calls that are done with, refused or processed, are purged by age, from the moment they were done with:
 * after the days a call is kept, its body and headers are cleared and the moment is written, and a call
 * that names no sender's id is removed; the row of a call that names one stays, with its plugin and that
 * id, for the days a sender's id is kept, so a second arrival is still known after its body is gone
 * (R205). A cleared call says it was cleared and cannot be replayed.
 */
final readonly class IncomingWebhookRows
{
    /** The columns of a row a list reads: everything but the body and the headers. */
    private const array LIST_COLUMNS = ['id', 'public_id', 'plugin_id', 'record_key', 'state', 'proven', 'content_type', 'body_bytes', 'attempts', 'last_error', 'received_at', 'processed_at', 'body_cleared_at', 'ask_tries', 'asked_at', 'started_by'];

    /** The columns of a row, what is kept of the body and the headers as stored. */
    private const array COLUMNS = [...self::LIST_COLUMNS, 'kept_body', 'headers'];

    /** The purpose of the key what is kept of a call's body is encrypted under. */
    public const string PURPOSE_NAME = 'incomingWebhookBodies';

    /** The most characters of an error kept on a row. */
    private const int ERROR_MAX_LENGTH = 1000;

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  RollbackProofWrites  $outlasting  Keeps a refused call through a rollback.
     * @param  PublicIdGenerator  $ids  Each row's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the log.
     * @param  WebhookEventIds  $senderIds  Whether the sender's id is kept yet.
     * @param  Keyring  $keyring  Encrypts what is kept of a body.
     * @param  IncomingWebhookDigestKey  $digestKey  The key a record's key is digested under.
     */
    public function __construct(
        private WorkingStore $store,
        private RollbackProofWrites $outlasting,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private CursorPager $pager,
        private WebhookEventIds $senderIds,
        private Keyring $keyring,
        private IncomingWebhookDigestKey $digestKey,
    ) {}

    /**
     * The purpose what is kept of a call's body is encrypted for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

    /**
     * The form a record's key is stored, queued and locked in: a keyed digest of the plugin's key, in
     * hexadecimal, under a secret of its own ({@see IncomingWebhookDigestKey}). Two calls about one record
     * have one digest, and nobody who reads the table or a queued job learns the key, which can be a saved
     * method's token. A replacement of the master key leaves every record's digest as it was.
     *
     * @param  string  $pluginKey  The record's key, as the plugin names it.
     */
    public function recordKeyOf(#[\SensitiveParameter] string $pluginKey): string
    {
        return hash_hmac('sha256', $pluginKey, $this->digestKey->key());
    }

    /**
     * Store a call that was proven, or that is to be proven by asking its sender back, to wait for its
     * record's job.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $recordKey  The record it is about, as {@see recordKeyOf()} gives it.
     * @param  IncomingWebhook  $call  The call as it arrived.
     * @param  string  $kept  What its receiver keeps of its body, stored encrypted in place of the body.
     * @param  bool  $proven  Whether it was proven at the door.
     * @param  list<string>  $keptHeaders  The headers, by lower-case name, its plugin keeps after the door.
     * @param  string  $callerAddress  Where it came from, as a limit counts it.
     * @param  ?string  $senderCallId  The sender's own id for the call, which is unique for its plugin;
     *                                 null where its plugin reads none.
     * @param  bool  $counted  Whether it was counted as a failure of the incoming notification class
     *                         against its address as it was stored, so the count is taken back once it is
     *                         proven ({@see takeBackCount()}).
     */
    public function store(int $pluginRecordId, string $recordKey, IncomingWebhook $call, #[\SensitiveParameter] string $kept, bool $proven, array $keptHeaders, string $callerAddress, ?string $senderCallId = null, bool $counted = false): IncomingWebhookRow
    {
        $headers = array_intersect_key($call->headers, array_flip($keptHeaders));
        $row = $this->newRow($pluginRecordId, $recordKey, IncomingWebhookState::Waiting, $proven, $call, $headers, null, $callerAddress);
        $row['kept_body'] = $this->keyring->encrypt(self::purpose(), $kept);
        $row['counted'] = $counted;
        if ($this->senderIds->isKept()) {
            $row['sender_call_id'] = $senderCallId;
        }
        $id = $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->insertGetId($row));

        return $this->rowOf((object) [...$row, 'id' => $id, 'ask_tries' => 0, 'asked_at' => null, 'started_by' => null]);
    }

    /**
     * Whether a call with the sender's own id is stored for a plugin already: its second arrival. While
     * the column's migration is pending no id is kept, and no call has arrived before.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $senderCallId  The sender's id for the call.
     */
    public function arrivedBefore(int $pluginRecordId, string $senderCallId): bool
    {
        return $this->senderIds->isKept()
            && $this->store->table(WorkingTable::IncomingWebhooks)->where('plugin_id', $pluginRecordId)->where('sender_call_id', $senderCallId)->exists();
    }

    /**
     * Store a call refused at the door, for the log, with nothing of its body but its size. It is kept even
     * when the operation that refused it rolls back.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  IncomingWebhook  $call  The call.
     * @param  string  $reason  Why it was refused, in words that carry nothing of it.
     * @param  string  $callerAddress  Where it came from, as a limit counts it.
     */
    public function storeRefused(int $pluginRecordId, IncomingWebhook $call, string $reason, string $callerAddress): void
    {
        $row = $this->newRow($pluginRecordId, null, IncomingWebhookState::Refused, false, $call, [], $reason, $callerAddress);
        $this->outlasting->write(function () use ($row): void {
            $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): bool => $table->insert($row));
        });
    }

    /**
     * The first call about a record that is not done with: waiting, or failed and holding the rest.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $recordKey  The record.
     */
    public function next(int $pluginRecordId, string $recordKey): ?IncomingWebhookRow
    {
        $row = $this->store->table(WorkingTable::IncomingWebhooks)->select(self::COLUMNS)
            ->where('plugin_id', $pluginRecordId)->where('record_key', $recordKey)
            ->whereIn('state', [IncomingWebhookState::Waiting->value, IncomingWebhookState::Failed->value])
            ->orderBy('id')->first();

        return $row === null ? null : $this->rowOf($row);
    }

    /**
     * A row, by its id.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?IncomingWebhookRow
    {
        $row = $this->store->table(WorkingTable::IncomingWebhooks)->select(self::COLUMNS)->where('public_id', $publicId)->first();

        return $row === null ? null : $this->rowOf($row);
    }

    /**
     * One page of the log, the newest first.
     *
     * @param  list<int>  $pluginRecordIds  Only these plugins' calls, by their records' row keys; none lists nothing.
     * @param  ?IncomingWebhookState  $state  Only calls in this state.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<IncomingWebhookRow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(array $pluginRecordIds, ?IncomingWebhookState $state, PageRequest $page): Page|Refusal
    {
        $rows = $this->pager->page($this->listQuery($pluginRecordIds, $state), $page);
        if ($rows instanceof Refusal) {
            return $rows;
        }
        $items = [];
        foreach ($rows->items as $row) {
            if ($row instanceof \stdClass) {
                $items[] = $this->rowOf($row);
            }
        }

        return $rows->withItems($items);
    }

    /**
     * A call's neighbors in the log as the same filters keep it, read from the same query as a page of it
     * ({@see self::page()}), without the bodies: the calls on either side of it, its place and the total. A
     * call the filters do not keep keeps its place by its row key and is answered as not in the list.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  list<int>  $pluginRecordIds  Only these plugins' calls, by their records' row keys; none lists nothing.
     * @param  ?IncomingWebhookState  $state  Only calls in this state.
     * @return Neighbors<IncomingWebhookRow>
     *
     * @throws \LogicException When a stored id or state is not one this table writes.
     */
    public function neighbors(IncomingWebhookRow $row, array $pluginRecordIds, ?IncomingWebhookState $state): Neighbors
    {
        $placed = new \stdClass;
        $placed->id = $row->id;

        return $this->pager->neighbors($this->listQuery($pluginRecordIds, $state), $placed)->map(fn (mixed $neighbor): IncomingWebhookRow => $this->rowOf((object) $neighbor));
    }

    /**
     * The query of every call the log's filters keep, the newest first, without the bodies: the log pages
     * it, and a call's place is read from it.
     *
     * @param  list<int>  $pluginRecordIds  Only these plugins' calls, by their records' row keys; none lists nothing.
     * @param  ?IncomingWebhookState  $state  Only calls in this state.
     */
    private function listQuery(array $pluginRecordIds, ?IncomingWebhookState $state): Builder
    {
        return $this->store->table(WorkingTable::IncomingWebhooks)->select(self::LIST_COLUMNS)
            ->whereIn('plugin_id', $pluginRecordIds)
            ->when($state !== null, static fn (Builder $query): Builder => $query->where('state', $state?->value))
            ->orderByDesc('id');
    }

    /**
     * How many of a plugin's calls are not done with: waiting, or failed.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     */
    public function unfinished(int $pluginRecordId): int
    {
        return $this->store->table(WorkingTable::IncomingWebhooks)->where('plugin_id', $pluginRecordId)
            ->whereIn('state', [IncomingWebhookState::Waiting->value, IncomingWebhookState::Failed->value])->count();
    }

    /**
     * The records of a plugin that have calls waiting.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @return list<string> Each record's key, once.
     */
    public function waitingRecords(int $pluginRecordId): array
    {
        $keys = [];
        foreach ($this->store->table(WorkingTable::IncomingWebhooks)->where('plugin_id', $pluginRecordId)
            ->where('state', IncomingWebhookState::Waiting->value)->whereNotNull('record_key')->distinct()->orderBy('record_key')->pluck('record_key') as $key) {
            $keys[] = (string) $key;
        }

        return $keys;
    }

    /**
     * Mark a call proven by asking its sender back, with the sender's own id for it where the answer gave
     * one, kept as the door keeps the id of a call it proved. While the column's migration is pending no
     * id is kept.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  ?string  $senderCallId  The sender's id for the call, unique for its plugin; null for none.
     */
    public function markProven(IncomingWebhookRow $row, ?string $senderCallId = null): void
    {
        $columns = ['proven' => true];
        if ($senderCallId !== null && $this->senderIds->isKept()) {
            $columns['sender_call_id'] = $senderCallId;
        }
        $this->update($row, $columns);
    }

    /**
     * Mark a call processed, and proven with it, in one statement: one more attempt, and no error. A call
     * proven by asking back and taken as done, as a second arrival of a call taken before, is so marked
     * whole, so a worker that stops between two steps never leaves it proven and still waiting (R205).
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    public function markProcessed(IncomingWebhookRow $row): void
    {
        $this->update($row, ['state' => IncomingWebhookState::Processed->value, 'proven' => true, 'attempts' => $row->attempts + 1, 'last_error' => null, 'processed_at' => $this->stamp()]);
    }

    /**
     * Mark a call begun by one run of a job, under its record's work lock, so a job that fails for good
     * settles only a call it began ({@see startedBy()}).
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $run  The job's run.
     * @return IncomingWebhookRow The call as it now is.
     */
    public function markStarted(IncomingWebhookRow $row, string $run): IncomingWebhookRow
    {
        $this->update($row, ['started_by' => $run]);

        return $this->copy($row, startedBy: $run);
    }

    /**
     * Mark a call failed, so it holds the later calls about its record: one more attempt, and what it
     * failed with.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $error  What it failed with, in words that carry nothing of it.
     */
    public function markFailed(IncomingWebhookRow $row, string $error): void
    {
        $this->update($row, ['state' => IncomingWebhookState::Failed->value, 'attempts' => $row->attempts + 1, 'last_error' => mb_substr($error, 0, self::ERROR_MAX_LENGTH)]);
    }

    /**
     * Mark a call refused, when it could not be proven after it was stored: one more attempt, why, and
     * the moment, from which the purge ages it, since a call may wait long for its sender. Nothing of its
     * body is kept from then on, as a call refused at the door keeps nothing.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $reason  Why, in words that carry nothing of it.
     */
    public function markRefused(IncomingWebhookRow $row, string $reason): void
    {
        $this->update($row, ['state' => IncomingWebhookState::Refused->value, 'attempts' => $row->attempts + 1, 'last_error' => mb_substr('Not proven: '.$reason, 0, self::ERROR_MAX_LENGTH), 'kept_body' => null, 'processed_at' => $this->stamp()]);
    }

    /**
     * A call read again under its row's lock, to be given up, without what is kept of its body: what is
     * kept is not decrypted, so a call whose kept body no key reads can be given up too. Null when the
     * call is gone.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    public function lockedToGiveUp(IncomingWebhookRow $row): ?IncomingWebhookRow
    {
        $locked = $this->store->table(WorkingTable::IncomingWebhooks)->select(self::LIST_COLUMNS)->where('id', $row->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->rowOf($locked);
    }

    /**
     * Mark a call refused because an admin gave it up, so it holds its record's later calls no more and
     * is purged by age like any refused call, counted from the moment it was given up (R213); the words
     * that say who gave it up go before what it last failed with. Whether it may be given up is the
     * caller's to decide, on the call read under its lock ({@see lockedToGiveUp()}). What was kept of a
     * call nobody proved, or of one no key reads, is cleared with it; a proven call keeps what was kept
     * until the purge, so it can be replayed (INT-9, R350).
     *
     * @param  IncomingWebhookRow  $row  The call, read under its lock.
     * @param  string  $byWhom  Who gave it up, in words that follow "Given up by": "the admin <id>".
     * @param  bool  $clearKept  Whether what was kept of its body is cleared.
     */
    public function giveUp(IncomingWebhookRow $row, string $byWhom, bool $clearKept): void
    {
        $columns = [
            'state' => IncomingWebhookState::Refused->value,
            'last_error' => mb_substr("Given up by {$byWhom}. ".($row->lastError ?? ''), 0, self::ERROR_MAX_LENGTH),
            'processed_at' => $this->stamp(),
        ];
        if ($clearKept) {
            $columns['kept_body'] = null;
        }
        $this->update($row, $columns);
    }

    /**
     * Count one try that could not reach the sender of an unproven call, which goes on waiting: one more
     * attempt, one more try at asking, the moment it was asked, and what it failed with.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $error  What it failed with, in words that carry nothing of it.
     * @return IncomingWebhookRow The call as it now is.
     */
    public function markUnreached(IncomingWebhookRow $row, string $error): IncomingWebhookRow
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $lastError = mb_substr('Not yet proven: '.$error, 0, self::ERROR_MAX_LENGTH);
        $this->update($row, ['attempts' => $row->attempts + 1, 'ask_tries' => $row->askTries + 1, 'asked_at' => $now->format('Y-m-d H:i:s.uP'), 'last_error' => $lastError]);

        return $this->copy($row, attempts: $row->attempts + 1, lastError: $lastError, askTries: $row->askTries + 1, askedAt: $now->toDateTimeImmutable());
    }

    /**
     * Whether a call of a plugin other than the one given still waits for a sender that could not be
     * asked in the tries given: unproven, waiting, and tried at least that often.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  int  $tries  The tries.
     * @param  int  $exceptRowId  The call left out.
     */
    public function othersWaitForTheirSender(int $pluginRecordId, int $tries, int $exceptRowId): bool
    {
        return $this->waitingForSender($pluginRecordId, $tries)->where('id', '!=', $exceptRowId)->exists();
    }

    /**
     * How many calls wait for a sender that could not be asked in the tries given, and since when: the
     * moment the first of them arrived.
     *
     * @param  ?int  $pluginRecordId  Only this plugin's calls; null for every plugin's.
     * @param  int  $tries  The tries.
     * @return array{0: int, 1: ?\DateTimeImmutable}
     */
    public function waitForTheirSender(?int $pluginRecordId, int $tries): array
    {
        $found = $this->waitingForSender($pluginRecordId, $tries)->selectRaw('count(*) as calls, min(received_at) as since')->first();
        $calls = $found === null ? 0 : (int) $found->calls;
        $since = $found === null || $found->since === null ? null : CarbonImmutable::parse((string) $found->since)->utc()->toDateTimeImmutable();

        return [$calls, $since];
    }

    /**
     * How many of a plugin's calls wait unproven, to be asked about.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     */
    public function waitingUnproven(int $pluginRecordId): int
    {
        return $this->store->table(WorkingTable::IncomingWebhooks)->where('plugin_id', $pluginRecordId)
            ->where('state', IncomingWebhookState::Waiting->value)->where('proven', false)->count();
    }

    /**
     * The address a call was counted against as it was stored, as a failure of the incoming notification
     * class, its mark cleared now, once, for its caller to take the count back where it still stands: null
     * when it was not counted, or its count was taken back before.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    public function takeBackCount(IncomingWebhookRow $row): ?string
    {
        $address = $this->store->table(WorkingTable::IncomingWebhooks)->where('id', $row->id)->where('counted', true)->value('caller_address');
        if (! is_string($address)) {
            return null;
        }
        $taken = $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->where('id', $row->id)->where('counted', true)->update(['counted' => false]));

        return $taken === 1 ? $address : null;
    }

    /**
     * The waiting unproven calls tried at least so often.
     *
     * @param  ?int  $pluginRecordId  Only this plugin's calls; null for every plugin's.
     * @param  int  $tries  The tries.
     */
    private function waitingForSender(?int $pluginRecordId, int $tries): Builder
    {
        return $this->store->table(WorkingTable::IncomingWebhooks)
            ->when($pluginRecordId !== null, static fn (Builder $query): Builder => $query->where('plugin_id', $pluginRecordId))
            ->where('state', IncomingWebhookState::Waiting->value)->where('proven', false)->where('ask_tries', '>=', $tries);
    }

    /**
     * Purge the calls that are done with, refused or processed, by the age of their last moment: the
     * moment each was processed, refused when its sender was asked, or given up; for one refused at the
     * door, the moment it arrived.
     * So a call that failed long ago and is given up today is kept the days given from today. Past the
     * days a call is kept, a call that names no sender's id is removed, and one that names one has its
     * body and headers cleared and the moment written; past the days a sender's id is kept, that row is
     * removed too. A call that waits or has failed is never touched: it is still to be worked.
     *
     * @param  int  $keepDays  How many days a call is kept whole, 1 or more.
     * @param  int  $senderIdKeepDays  How many days the row of a call that names its sender's id is kept,
     *                                 its body cleared; never fewer than the days a call is kept.
     * @return int How many rows were removed or cleared.
     */
    public function purge(int $keepDays, int $senderIdKeepDays): int
    {
        $keepDays = max(1, $keepDays);
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $before = $now->subDays($keepDays)->format('Y-m-d H:i:s.uP');
        $idsBefore = $now->subDays(max($keepDays, $senderIdKeepDays))->format('Y-m-d H:i:s.uP');
        $done = static fn (Builder $table, string $moment): Builder => $table
            ->whereIn('state', [IncomingWebhookState::Refused->value, IncomingWebhookState::Processed->value])
            ->where('received_at', '<', $moment)
            ->where(static fn (Builder $last): Builder => $last->whereNull('processed_at')->orWhere('processed_at', '<', $moment));
        $keepsIds = $this->senderIds->isKept();
        $stamp = $now->format('Y-m-d H:i:s.uP');

        return $this->store->write(WorkingTable::IncomingWebhooks, static function (Builder $table) use ($done, $before, $idsBefore, $keepsIds, $stamp): int {
            if (! $keepsIds) {
                return $done($table->clone(), $before)->delete();
            }
            $removed = $done($table->clone(), $before)->whereNull('sender_call_id')->delete();
            $removed += $done($table->clone(), $idsBefore)->whereNotNull('sender_call_id')->delete();

            return $removed + $done($table->clone(), $before)->whereNotNull('sender_call_id')->whereNull('body_cleared_at')
                ->update(['kept_body' => null, 'headers' => null, 'body_cleared_at' => $stamp]);
        });
    }

    /**
     * Put a call back to wait for its record's job, worked as at its arrival: its tries at asking its
     * sender start again, so a replayed call has its delays again, and its attempts stay the total. A call
     * refused at the door named no record, so it is given one of its own.
     *
     * Only while what was kept of it is still there: a purge that cleared it since the call was read
     * leaves it as the purge left it.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @return ?IncomingWebhookRow The call as it now is; null when nothing of it is kept now.
     */
    public function requeue(IncomingWebhookRow $row): ?IncomingWebhookRow
    {
        $recordKey = $row->recordKey ?? 'call:'.$row->publicId->value;
        $columns = ['state' => IncomingWebhookState::Waiting->value, 'record_key' => $recordKey, 'ask_tries' => 0, 'asked_at' => null, 'started_by' => null];
        $requeued = $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->where('id', $row->id)->whereNotNull('kept_body')->update($columns));

        return $requeued === 1 ? $this->copy($row, recordKey: $recordKey, state: IncomingWebhookState::Waiting, askTries: 0, askedAt: null, startedBy: null) : null;
    }

    /**
     * A row with some of its facts changed; a fact passed as the row's own sentinel keeps its value.
     *
     * @param  IncomingWebhookRow  $row  The row.
     * @param  string|false|null  $recordKey  Its record; false keeps it.
     * @param  ?IncomingWebhookState  $state  Its state; null keeps it.
     * @param  ?int  $attempts  Its attempts; null keeps them.
     * @param  string|false|null  $lastError  Its error; false keeps it.
     * @param  ?int  $askTries  Its tries at asking; null keeps them.
     * @param  \DateTimeImmutable|false|null  $askedAt  When it was last asked; false keeps it.
     * @param  string|false|null  $startedBy  The run that began it; false keeps it.
     */
    private function copy(
        IncomingWebhookRow $row,
        string|false|null $recordKey = false,
        ?IncomingWebhookState $state = null,
        ?int $attempts = null,
        string|false|null $lastError = false,
        ?int $askTries = null,
        \DateTimeImmutable|false|null $askedAt = false,
        string|false|null $startedBy = false,
    ): IncomingWebhookRow {
        return new IncomingWebhookRow(
            $row->id, $row->publicId, $row->pluginRecordId, $recordKey === false ? $row->recordKey : $recordKey, $state ?? $row->state, $row->proven,
            $row->contentType, $row->body, $row->bodyBytes, $row->headers, $attempts ?? $row->attempts, $lastError === false ? $row->lastError : $lastError,
            $row->receivedAt, $row->processedAt, $row->bodyClearedAt, $askTries ?? $row->askTries, $askedAt === false ? $row->askedAt : $askedAt, $startedBy === false ? $row->startedBy : $startedBy,
            $row->keptUnreadable,
        );
    }

    /**
     * Write some columns of one row.
     *
     * @param  IncomingWebhookRow  $row  The row.
     * @param  array<string, string|int|bool|null>  $columns  The columns.
     */
    private function update(IncomingWebhookRow $row, array $columns): void
    {
        $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->where('id', $row->id)->update($columns));
    }

    /**
     * The columns of a new row.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  ?string  $recordKey  The record it is about.
     * @param  IncomingWebhookState  $state  Its state.
     * @param  bool  $proven  Whether it is proven.
     * @param  IncomingWebhook  $call  The call.
     * @param  array<string, string>  $headers  The headers kept.
     * @param  ?string  $error  Why it was refused.
     * @param  string  $callerAddress  Where it came from, as a limit counts it.
     * @return array<string, string|int|bool|null>
     */
    private function newRow(int $pluginRecordId, ?string $recordKey, IncomingWebhookState $state, bool $proven, IncomingWebhook $call, array $headers, ?string $error, string $callerAddress): array
    {
        return [
            'public_id' => $this->ids->next()->value,
            'plugin_id' => $pluginRecordId,
            'record_key' => $recordKey,
            'state' => $state->value,
            'proven' => $proven,
            'content_type' => $call->contentType === null ? null : mb_substr($call->contentType, 0, 200),
            'kept_body' => null,
            'body_bytes' => strlen($call->body),
            'headers' => $headers === [] ? null : json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'attempts' => 0,
            'last_error' => $error === null ? null : mb_substr('Not proven: '.$error, 0, self::ERROR_MAX_LENGTH),
            'received_at' => CarbonImmutable::instance($call->receivedAt)->utc()->format('Y-m-d H:i:s.uP'),
            'processed_at' => null,
            'body_cleared_at' => null,
            'caller_address' => $callerAddress,
        ];
    }

    /**
     * The address a call came from, as a limit counts it; null for a call stored before it was kept.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    public function callerAddressOf(IncomingWebhookRow $row): ?string
    {
        $address = $this->store->table(WorkingTable::IncomingWebhooks)->where('id', $row->id)->value('caller_address');

        return is_string($address) ? $address : null;
    }

    /**
     * A row as read, with what is kept of its body decrypted; one read for a list has no body and no
     * headers. What is kept that does not decrypt with the keys this process holds is read as no body,
     * and the row says so, so such a call can be read, listed, failed by its job and given up (SEC-64,
     * INT-15).
     *
     * @param  \stdClass  $row  The columns.
     *
     * @throws \LogicException When a stored id or state is not one this table writes.
     */
    private function rowOf(\stdClass $row): IncomingWebhookRow
    {
        $body = null;
        $unreadable = false;
        if (property_exists($row, 'kept_body') && $row->kept_body !== null) {
            try {
                $body = $this->keyring->decrypt(self::purpose(), (string) $row->kept_body);
            } catch (UnreadableSecret) {
                $unreadable = true;
            }
        }
        $headers = [];
        $decoded = property_exists($row, 'headers') && $row->headers !== null ? json_decode((string) $row->headers, true) : null;
        foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
            if (is_string($value)) {
                $headers[(string) $name] = $value;
            }
        }
        $publicId = PublicId::fromText((string) $row->public_id);
        $state = IncomingWebhookState::tryFrom((string) $row->state);
        if (! $publicId instanceof PublicId || $state === null) {
            throw new \LogicException('An incoming webhook row holds an id and a state this table writes.');
        }

        return new IncomingWebhookRow(
            (int) $row->id,
            $publicId,
            (int) $row->plugin_id,
            $row->record_key === null ? null : (string) $row->record_key,
            $state,
            (bool) $row->proven,
            $row->content_type === null ? null : (string) $row->content_type,
            $body,
            (int) $row->body_bytes,
            $headers,
            (int) $row->attempts,
            $row->last_error === null ? null : (string) $row->last_error,
            CarbonImmutable::parse((string) $row->received_at)->utc()->toDateTimeImmutable(),
            $row->processed_at === null ? null : CarbonImmutable::parse((string) $row->processed_at)->utc()->toDateTimeImmutable(),
            ! property_exists($row, 'body_cleared_at') || $row->body_cleared_at === null ? null : CarbonImmutable::parse((string) $row->body_cleared_at)->utc()->toDateTimeImmutable(),
            (int) $row->ask_tries,
            $row->asked_at === null ? null : CarbonImmutable::parse((string) $row->asked_at)->utc()->toDateTimeImmutable(),
            $row->started_by === null ? null : (string) $row->started_by,
            $unreadable,
        );
    }

    /**
     * The time now, as the database is given it.
     */
    private function stamp(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
    }
}
