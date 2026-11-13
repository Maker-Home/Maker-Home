<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Enums\IncomingWebhooks\IncomingWebhookListedState;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Integrations\RollbackProofWrites;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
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
 * it. A failed row holds the later rows of its record; a refused one holds nothing.
 */
final readonly class IncomingWebhookRows
{
    /** The columns of a row, the body as stored. */
    private const array COLUMNS = ['id', 'public_id', 'provider_id', 'record_key', 'state', 'proven', 'content_type', 'body_base64', 'attempts', 'last_error', 'received_at', 'processed_at'];

    /** The most characters of an error kept on a row. */
    private const int ERROR_MAX_LENGTH = 1000;

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  RollbackProofWrites  $outlasting  Keeps a refused call through a rollback.
     * @param  PublicIdGenerator  $ids  Each row's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the log.
     */
    public function __construct(
        private WorkingStore $store,
        private RollbackProofWrites $outlasting,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private CursorPager $pager,
    ) {}

    /**
     * Store a call that was proven, or that is to be proven by asking its sender back, to wait for its
     * record's job.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $recordKey  The record it is about.
     * @param  IncomingCall  $call  The call.
     * @param  bool  $proven  Whether it was proven at the door.
     */
    public function store(int $providerRecordId, string $recordKey, IncomingCall $call, bool $proven): IncomingWebhookRow
    {
        $row = $this->newRow($providerRecordId, $recordKey, IncomingWebhookState::Waiting, $proven, $call, null);
        $id = $this->store->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->insertGetId($row));

        return $this->rowOf((object) [...$row, 'id' => $id]);
    }

    /**
     * Store a call refused at the door, for the log. It is kept even when the operation that refused it
     * rolls back.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  IncomingCall  $call  The call.
     * @param  string  $reason  Why it was refused, in words that carry nothing of it.
     */
    public function storeRefused(int $providerRecordId, IncomingCall $call, string $reason): void
    {
        $row = $this->newRow($providerRecordId, null, IncomingWebhookState::Refused, false, $call, $reason);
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
     * @param  ?IncomingWebhookListedState  $state  Only calls in this state.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<IncomingWebhookRow>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?int $providerRecordId, ?IncomingWebhookListedState $state, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::IncomingWebhooks)->select(self::COLUMNS)
            ->when($providerRecordId !== null, static fn (Builder $query): Builder => $query->where('provider_id', $providerRecordId))
            ->when($state !== null, static fn (Builder $query): Builder => $query->whereIn('state', array_map(static fn (IncomingWebhookState $one): string => $one->value, $state?->states() ?? [])))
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
     * Mark a call proven by asking its sender back.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    public function markProven(IncomingWebhookRow $row): void
    {
        $this->update($row, ['proven' => true]);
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
     * Mark a call refused, when asking its sender back did not prove it: one more attempt, and why.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $reason  Why, in words that carry nothing of it.
     */
    public function markRefused(IncomingWebhookRow $row, string $reason): void
    {
        $this->update($row, ['state' => IncomingWebhookState::Refused->value, 'attempts' => $row->attempts + 1, 'last_error' => mb_substr('Not proven: '.$reason, 0, self::ERROR_MAX_LENGTH)]);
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
            $row->contentType, $row->body, $row->attempts, $row->lastError, $row->receivedAt, $row->processedAt,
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
     * @param  ?string  $error  Why it was refused.
     * @return array<string, string|int|bool|null>
     */
    private function newRow(int $providerRecordId, ?string $recordKey, IncomingWebhookState $state, bool $proven, IncomingCall $call, ?string $error): array
    {
        return [
            'public_id' => $this->ids->next()->value,
            'provider_id' => $providerRecordId,
            'record_key' => $recordKey,
            'state' => $state->value,
            'proven' => $proven,
            'content_type' => $call->contentType === null ? null : mb_substr($call->contentType, 0, 200),
            'body_base64' => base64_encode($call->body),
            'attempts' => 0,
            'last_error' => $error === null ? null : mb_substr('Not proven: '.$error, 0, self::ERROR_MAX_LENGTH),
            'received_at' => CarbonImmutable::instance($call->receivedAt)->utc()->format('Y-m-d H:i:s.uP'),
            'processed_at' => null,
        ];
    }

    /**
     * A row as read.
     *
     * @param  \stdClass  $row  The columns.
     *
     * @throws \LogicException When a stored id or state is not one this table writes.
     */
    private function rowOf(\stdClass $row): IncomingWebhookRow
    {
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
            (string) base64_decode((string) $row->body_base64, true),
            (int) $row->attempts,
            $row->last_error === null ? null : (string) $row->last_error,
            CarbonImmutable::parse((string) $row->received_at)->utc()->toDateTimeImmutable(),
            $row->processed_at === null ? null : CarbonImmutable::parse((string) $row->processed_at)->utc()->toDateTimeImmutable(),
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
