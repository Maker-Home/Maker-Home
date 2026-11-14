<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\IncomingWebhooks\SenderCallIds;
use App\Contracts\SettingsReader;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Integrations\RollbackProofWrites;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The webhook queue's rows (docs/design.md OPS-13, D164): the one place the working table
 * `incoming_webhooks` is written and read.
 *
 * A row's id is the order its call arrived in, and the calls about one record of one provider are worked
 * in that order. A call refused at the door is kept through the rollback of the operation that refused
 * it. A failed row holds the later rows of its record; a refused one holds nothing. A refused call keeps
 * its body only when it is no larger than the setting allows, so a caller with no proof cannot fill the
 * disk; its size is kept either way. A proven call keeps the sender's own id for it where its provider
 * reads one, unique for the provider, so a second arrival of it is known; while the migration of that
 * column is pending, nothing of it is written or read ({@see SenderCallIds}). A list reads no body and no
 * headers: only one call read, and the worker, read them. Calls that are done with, refused or
 * processed, are purged by age, from the moment they were done with.
 */
final readonly class IncomingWebhookRows
{
    /** The columns of a row a list reads: everything but the body and the headers. */
    private const array LIST_COLUMNS = ['id', 'public_id', 'provider_id', 'record_key', 'state', 'proven', 'content_type', 'body_bytes', 'attempts', 'last_error', 'received_at', 'processed_at'];

    /** The columns of a row, the body and the headers as stored. */
    private const array COLUMNS = [...self::LIST_COLUMNS, 'body_base64', 'headers'];

    /** The most characters of an error kept on a row. */
    private const int ERROR_MAX_LENGTH = 1000;

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  RollbackProofWrites  $outlasting  Keeps a refused call through a rollback.
     * @param  PublicIdGenerator  $ids  Each row's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the log.
     * @param  SettingsReader  $settings  How much of a refused call is kept.
     * @param  SenderCallIds  $senderIds  Whether the sender's id is kept yet.
     */
    public function __construct(
        private WorkingStore $store,
        private RollbackProofWrites $outlasting,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private CursorPager $pager,
        private SettingsReader $settings,
        private SenderCallIds $senderIds,
    ) {}

    /**
     * Store a call that was proven, or that is to be proven by asking its sender back, to wait for its
     * record's job.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $recordKey  The record it is about.
     * @param  IncomingCall  $call  The call.
     * @param  bool  $proven  Whether it was proven at the door.
     * @param  list<string>  $keptHeaders  The headers, by lower-case name, its provider keeps after the door.
     * @param  string  $callerAddress  Where it came from, as a limit counts it.
     * @param  ?string  $senderCallId  The sender's own id for the call, which is unique for its provider;
     *                                 null where its provider reads none.
     */
    public function store(int $providerRecordId, string $recordKey, IncomingCall $call, bool $proven, array $keptHeaders, string $callerAddress, ?string $senderCallId = null): IncomingWebhookRow
    {
        $headers = array_intersect_key($call->headers, array_flip($keptHeaders));
        $row = $this->newRow($providerRecordId, $recordKey, IncomingWebhookState::Waiting, $proven, $call, $headers, null, $callerAddress);
        if ($this->senderIds->areKept()) {
            $row['sender_call_id'] = $senderCallId;
        }
        $id = $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->insertGetId($row));

        return $this->rowOf((object) [...$row, 'id' => $id]);
    }

    /**
     * Whether a call with the sender's own id is stored for a provider already: its second arrival. While
     * the column's migration is pending no id is kept, and no call has arrived before.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $senderCallId  The sender's id for the call.
     */
    public function arrivedBefore(int $providerRecordId, string $senderCallId): bool
    {
        return $this->senderIds->areKept()
            && $this->store->table(WorkingTable::IncomingWebhooks)->where('provider_id', $providerRecordId)->where('sender_call_id', $senderCallId)->exists();
    }

    /**
     * Store a call refused at the door, for the log, with its body only when it is small enough. It is
     * kept even when the operation that refused it rolls back.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  IncomingCall  $call  The call.
     * @param  string  $reason  Why it was refused, in words that carry nothing of it.
     * @param  string  $callerAddress  Where it came from, as a limit counts it.
     */
    public function storeRefused(int $providerRecordId, IncomingCall $call, string $reason, string $callerAddress): void
    {
        $row = $this->newRow($providerRecordId, null, IncomingWebhookState::Refused, false, $call, [], $reason, $callerAddress);
        if (strlen($call->body) > $this->refusedBodyBytes()) {
            $row['body_base64'] = null;
        }
        $this->outlasting->write(function () use ($row): void {
            $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): bool => $table->insert($row));
        });
    }

    /**
     * The first call about a record that is not done with: waiting, or failed and holding the rest.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $recordKey  The record.
     */
    public function next(int $providerRecordId, string $recordKey): ?IncomingWebhookRow
    {
        $row = $this->store->table(WorkingTable::IncomingWebhooks)->select(self::COLUMNS)
            ->where('provider_id', $providerRecordId)->where('record_key', $recordKey)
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
     * @param  ?int  $providerRecordId  Only this provider's calls; null for every provider's.
     * @param  ?IncomingWebhookState  $state  Only calls in this state.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<IncomingWebhookRow>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?int $providerRecordId, ?IncomingWebhookState $state, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::IncomingWebhooks)->select(self::LIST_COLUMNS)
            ->when($providerRecordId !== null, static fn (Builder $query): Builder => $query->where('provider_id', $providerRecordId))
            ->when($state !== null, static fn (Builder $query): Builder => $query->where('state', $state?->value))
            ->orderByDesc('id');
        $rows = $this->pager->page($query, $page);
        if ($rows instanceof Refusal) {
            return $rows;
        }
        $items = [];
        foreach ($rows->items as $row) {
            if ($row instanceof \stdClass) {
                $items[] = $this->rowOf($row);
            }
        }

        return new Page($items, $rows->nextCursor);
    }

    /**
     * How many of a provider's calls are not done with: waiting, or failed.
     *
     * @param  int  $providerRecordId  The provider's record.
     */
    public function unfinished(int $providerRecordId): int
    {
        return $this->store->table(WorkingTable::IncomingWebhooks)->where('provider_id', $providerRecordId)
            ->whereIn('state', [IncomingWebhookState::Waiting->value, IncomingWebhookState::Failed->value])->count();
    }

    /**
     * The records of a provider that have calls waiting.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @return list<string> Each record's key, once.
     */
    public function waitingRecords(int $providerRecordId): array
    {
        $keys = [];
        foreach ($this->store->table(WorkingTable::IncomingWebhooks)->where('provider_id', $providerRecordId)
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
     * @param  ?string  $senderCallId  The sender's id for the call, unique for its provider; null for none.
     */
    public function markProven(IncomingWebhookRow $row, ?string $senderCallId = null): void
    {
        $columns = ['proven' => true];
        if ($senderCallId !== null && $this->senderIds->areKept()) {
            $columns['sender_call_id'] = $senderCallId;
        }
        $this->update($row, $columns);
    }

    /**
     * Mark a call processed: one more attempt, and no error.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    public function markProcessed(IncomingWebhookRow $row): void
    {
        $this->update($row, ['state' => IncomingWebhookState::Processed->value, 'attempts' => $row->attempts + 1, 'last_error' => null, 'processed_at' => $this->stamp()]);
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
     * Mark a call refused, when it could not be proven after it was stored: one more attempt, and why.
     * Its body is kept only as a call refused at the door keeps it.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $reason  Why, in words that carry nothing of it.
     */
    public function markRefused(IncomingWebhookRow $row, string $reason): void
    {
        $columns = ['state' => IncomingWebhookState::Refused->value, 'attempts' => $row->attempts + 1, 'last_error' => mb_substr('Not proven: '.$reason, 0, self::ERROR_MAX_LENGTH)];
        if ($row->bodyBytes > $this->refusedBodyBytes()) {
            $columns['body_base64'] = null;
        }
        $this->update($row, $columns);
    }

    /**
     * Mark a call refused because an admin gave it up, so it holds its record's later calls no more and
     * is purged by age like any refused call, counted from the moment it was given up (R213). It is a
     * failed call, or, where the caller says so, a waiting one whose provider has no address now and so
     * would never be worked. Its body is kept whole, since it was stored as a proven call or one to be
     * proven, and a replay needs it; the words that say who gave it up go before what it last failed with.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $byWhom  Who gave it up, in words that follow "Given up by": "the admin <id>".
     * @param  bool  $waitingToo  Whether a waiting call may be given up too.
     * @return bool Whether it was failed, or waiting where that may be given up, and so is given up now.
     */
    public function giveUp(IncomingWebhookRow $row, string $byWhom, bool $waitingToo): bool
    {
        $columns = [
            'state' => IncomingWebhookState::Refused->value,
            'last_error' => mb_substr("Given up by {$byWhom}. ".($row->lastError ?? ''), 0, self::ERROR_MAX_LENGTH),
            'processed_at' => $this->stamp(),
        ];
        $from = $waitingToo ? [IncomingWebhookState::Failed->value, IncomingWebhookState::Waiting->value] : [IncomingWebhookState::Failed->value];

        return $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table
            ->where('id', $row->id)->whereIn('state', $from)->update($columns)) === 1;
    }

    /**
     * Count one try that could not reach the sender of an unproven call, which goes on waiting: one more
     * attempt, and what it failed with.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $error  What it failed with, in words that carry nothing of it.
     * @return int How many tries it has had.
     */
    public function markUnreached(IncomingWebhookRow $row, string $error): int
    {
        $this->update($row, ['attempts' => $row->attempts + 1, 'last_error' => mb_substr('Not yet proven: '.$error, 0, self::ERROR_MAX_LENGTH)]);

        return $row->attempts + 1;
    }

    /**
     * Remove the calls that are done with, refused or processed, whose last moment is longer ago than the
     * days given: the moment it was processed or given up, or, for one refused as it was proven, the
     * moment it arrived. So a call that failed long ago and is given up today is kept the days given from
     * today. A call that waits or has failed is never removed: it is still to be worked.
     *
     * @param  int  $keepDays  How many days a call is kept, 1 or more.
     * @return int How many were removed.
     */
    public function purge(int $keepDays): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->utc()->subDays(max(1, $keepDays))->format('Y-m-d H:i:s.uP');

        return $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table
            ->whereIn('state', [IncomingWebhookState::Refused->value, IncomingWebhookState::Processed->value])
            ->where('received_at', '<', $before)
            ->where(static fn (Builder $done): Builder => $done->whereNull('processed_at')->orWhere('processed_at', '<', $before))
            ->delete());
    }

    /**
     * Put a call back to wait for its record's job. A call refused at the door named no record, so it
     * is given one of its own.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @return IncomingWebhookRow The call as it now is.
     */
    public function requeue(IncomingWebhookRow $row): IncomingWebhookRow
    {
        $recordKey = $row->recordKey ?? 'call:'.$row->publicId->value;
        $this->update($row, ['state' => IncomingWebhookState::Waiting->value, 'record_key' => $recordKey]);

        return new IncomingWebhookRow(
            $row->id, $row->publicId, $row->providerRecordId, $recordKey, IncomingWebhookState::Waiting, $row->proven,
            $row->contentType, $row->body, $row->bodyBytes, $row->headers, $row->attempts, $row->lastError, $row->receivedAt, $row->processedAt,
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
     * @param  int  $providerRecordId  The provider's record.
     * @param  ?string  $recordKey  The record it is about.
     * @param  IncomingWebhookState  $state  Its state.
     * @param  bool  $proven  Whether it is proven.
     * @param  IncomingCall  $call  The call.
     * @param  array<string, string>  $headers  The headers kept.
     * @param  ?string  $error  Why it was refused.
     * @param  string  $callerAddress  Where it came from, as a limit counts it.
     * @return array<string, string|int|bool|null>
     */
    private function newRow(int $providerRecordId, ?string $recordKey, IncomingWebhookState $state, bool $proven, IncomingCall $call, array $headers, ?string $error, string $callerAddress): array
    {
        return [
            'public_id' => $this->ids->next()->value,
            'provider_id' => $providerRecordId,
            'record_key' => $recordKey,
            'state' => $state->value,
            'proven' => $proven,
            'content_type' => $call->contentType === null ? null : mb_substr($call->contentType, 0, 200),
            'body_base64' => base64_encode($call->body),
            'body_bytes' => strlen($call->body),
            'headers' => $headers === [] ? null : json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'attempts' => 0,
            'last_error' => $error === null ? null : mb_substr('Not proven: '.$error, 0, self::ERROR_MAX_LENGTH),
            'received_at' => CarbonImmutable::instance($call->receivedAt)->utc()->format('Y-m-d H:i:s.uP'),
            'processed_at' => null,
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
     * A row as read; one read for a list has no body and no headers.
     *
     * @param  \stdClass  $row  The columns.
     *
     * @throws \LogicException When a stored id or state is not one this table writes.
     */
    private function rowOf(\stdClass $row): IncomingWebhookRow
    {
        $body = property_exists($row, 'body_base64') && $row->body_base64 !== null ? (string) base64_decode((string) $row->body_base64, true) : null;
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
            (int) $row->provider_id,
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
        );
    }

    /**
     * The most bytes of a refused call's body that are kept.
     */
    private function refusedBodyBytes(): int
    {
        return $this->settings->integer(IncomingWebhookSettings::REFUSED_BODY_BYTES);
    }

    /**
     * The time now, as the database is given it.
     */
    private function stamp(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
    }
}
