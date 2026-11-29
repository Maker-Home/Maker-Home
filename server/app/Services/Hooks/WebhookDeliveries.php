<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Enums\WorkingTable;
use App\Http\Resources\Hooks\HookDelivery;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Audit\WorkingStore;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\WebhookDeliveryFilter;
use App\Support\Hooks\WebhookDeliveryRecord;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The delivery log of outgoing webhooks (docs/design.md INT-8, ADM-5, D154): each delivery of one hook to
 * one subscription, in its working table, with the body exactly as it is sent, where it stands, its tries
 * and the status the address last answered. The one place the table is written and read.
 *
 * The body is written when the hook is fanned out, from {@see HookDelivery} by the answer writer, so it
 * is what the contract declares; every try and every replay sends the same bytes, but for one change:
 * a subscription that no longer carries personal data is sent, and keeps, the body without the hook's
 * facts from its next try on. When a
 * subscription last had a delivery taken is read from here, never stored on the subscription.
 *
 * The log is kept for the days a setting gives: a delivery that is not waiting and has not changed for
 * longer is purged, but for each subscription's newest delivery taken, so when a subscription last had
 * one still reads true after the purge. A waiting one is never purged, since its job will still send
 * it. What a delivery of personal data sent is recorded on the audit path as an export when it is
 * taken ({@see WebhookSender}), so the purge removes no record that the data left.
 */
final readonly class WebhookDeliveries
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The columns a delivery is read with. */
    private const array COLUMNS = ['id', 'public_id', 'webhook_subscription_id', 'hook_name', 'state', 'attempts', 'last_attempt_at', 'next_attempt_at', 'last_status', 'body'];

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  PublicIdGenerator  $ids  Makes each delivery's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the log.
     * @param  AnswerWriter  $writer  Writes each body from its declaration.
     */
    public function __construct(
        private WorkingStore $store,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private CursorPager $pager,
        private AnswerWriter $writer,
    ) {}

    /**
     * Make the delivery of one hook to one subscription, waiting to be sent, in the caller's transaction.
     *
     * @param  WebhookSubscription  $subscription  The subscription.
     * @param  int  $hookRowId  The hook's row key in the outbox.
     * @param  HookAnnouncement  $hook  The hook.
     * @return string The delivery's public id.
     *
     * @throws \JsonException When the body cannot be written as JSON.
     */
    public function create(WebhookSubscription $subscription, int $hookRowId, HookAnnouncement $hook): string
    {
        $publicId = $this->ids->next()->value;
        $now = $this->now();
        $body = json_encode((object) $this->writer->fields(HookDelivery::of($hook, $subscription->carries_personal_data), Caller::nobody()), AnswerWriter::JSON_FLAGS);
        $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): bool => $deliveries->insert([
            'public_id' => $publicId,
            'webhook_subscription_id' => $subscription->id,
            'hook_outbox_id' => $hookRowId,
            'hook_name' => $hook->name->value,
            'body' => $body,
            'state' => WebhookDeliveryState::Waiting->value,
            'attempts' => 0,
            'last_attempt_at' => null,
            'next_attempt_at' => $now,
            'last_status' => null,
            'delivered_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return $publicId;
    }

    /**
     * A delivery by its public id, whatever it stands at.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?WebhookDeliveryRecord
    {
        $row = $this->read()->where('public_id', $publicId)->first();

        return $row === null ? null : self::record($row);
    }

    /**
     * One page of the deliveries a filter asks for, the newest first.
     *
     * @param  WebhookDeliveryFilter  $filter  Which deliveries.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<WebhookDeliveryRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(WebhookDeliveryFilter $filter, PageRequest $page): Page|Refusal
    {
        $rows = $this->pager->page($this->listQuery($filter), $page);
        if ($rows instanceof Refusal) {
            return $rows;
        }

        return $rows->withItems(array_map(self::record(...), $rows->items));
    }

    /**
     * A delivery's neighbors in the log as the same filter keeps it, read from the same query as a page of it
     * ({@see self::page()}): the deliveries on either side of it, its place and the total. A delivery the
     * filter does not keep keeps its place by its row key and is answered as not in the list.
     *
     * @param  WebhookDeliveryRecord  $delivery  The delivery.
     * @param  WebhookDeliveryFilter  $filter  Which deliveries the list keeps.
     * @return Neighbors<WebhookDeliveryRecord>
     */
    public function neighbors(WebhookDeliveryRecord $delivery, WebhookDeliveryFilter $filter): Neighbors
    {
        $row = new \stdClass;
        $row->id = $delivery->rowId;

        return $this->pager->neighbors($this->listQuery($filter), $row)->map(static fn (mixed $neighbor): WebhookDeliveryRecord => self::record((object) $neighbor));
    }

    /**
     * Record one try. A delivery taken once keeps the time it was taken, whatever a later try answers, so
     * a replay that fails never erases that it was delivered.
     *
     * @param  WebhookDeliveryRecord  $delivery  The delivery.
     * @param  ?int  $status  The HTTP status the address answered; null for no answer.
     * @param  WebhookDeliveryState  $state  Where it stands after the try.
     * @param  ?\DateTimeImmutable  $nextAttemptAt  When it is tried next; null when it is not.
     */
    public function recordAttempt(WebhookDeliveryRecord $delivery, ?int $status, WebhookDeliveryState $state, ?\DateTimeImmutable $nextAttemptAt): void
    {
        $now = $this->now();
        $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries->where('id', $delivery->rowId)->update([
            'state' => $state->value,
            'attempts' => $delivery->attempts + 1,
            'last_attempt_at' => $now,
            'next_attempt_at' => $nextAttemptAt?->format(self::MOMENT_FORMAT),
            'last_status' => $status,
            ...($state === WebhookDeliveryState::Delivered ? ['delivered_at' => $now] : []),
            'updated_at' => $now,
        ]));
    }

    /**
     * The deliveries that stand failed and can still be replayed, the oldest first: those of a
     * subscription that has not been removed, since a replay of any other is answered as not found. A
     * delivery leaves the list when it is replayed and when its subscription is removed. A delivery to a
     * piece of hardware's own subscription is never in it (INT-8): a piece switched off is no fault of the
     * system, and its going quiet is what is announced and queued; the delivery stays in the log.
     *
     * @param  ?string  $publicId  Only the delivery of this id; null for every one.
     * @return list<object{public_id: string, last_attempt_at: ?string, updated_at: string}>
     */
    public function replayableFailures(?string $publicId = null): array
    {
        $query = $this->store->table(WorkingTable::HookDeliveries)
            ->where('state', WebhookDeliveryState::Failed->value)
            ->whereExists(static function (Builder $subscriptions): void {
                $subscriptions->selectRaw('1')->from('webhook_subscriptions')
                    ->whereColumn('webhook_subscriptions.id', 'hook_deliveries.webhook_subscription_id')
                    ->whereNull('webhook_subscriptions.removed_at')
                    ->whereNull('webhook_subscriptions.hardware_id');
            });
        if ($publicId !== null) {
            $query->where('public_id', $publicId);
        }

        /** @var list<object{public_id: string, last_attempt_at: ?string, updated_at: string}> */
        return $query->orderBy('id')->get(['public_id', 'last_attempt_at', 'updated_at'])->all();
    }

    /**
     * Mark a delivery failed without sending it: its subscription was removed, or what was kept of it no
     * longer reads as a hook's body.
     *
     * @param  WebhookDeliveryRecord  $delivery  The delivery.
     */
    public function failUnsent(WebhookDeliveryRecord $delivery): void
    {
        $now = $this->now();
        $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries->where('id', $delivery->rowId)->update([
            'state' => WebhookDeliveryState::Failed->value,
            'next_attempt_at' => null,
            'updated_at' => $now,
        ]));
    }

    /**
     * Put a delivery back to be sent again from now, as it was, with its tries kept, unless it is waiting
     * already. The change is made only where the row is not waiting when it is written, so of two replays
     * at once only one puts it back.
     *
     * @param  WebhookDeliveryRecord  $delivery  The delivery.
     * @return bool Whether this call put it back; false when it was waiting already.
     */
    public function replay(WebhookDeliveryRecord $delivery): bool
    {
        $now = $this->now();

        return $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries
            ->where('id', $delivery->rowId)->where('state', '!=', WebhookDeliveryState::Waiting->value)->update([
                'state' => WebhookDeliveryState::Waiting->value,
                'next_attempt_at' => $now,
                'updated_at' => $now,
            ])) > 0;
    }

    /**
     * Mark a delivery failed because its job failed for good without recording its last try: it threw,
     * or its worker was ended. One already delivered or failed is left as it is.
     *
     * @param  string  $publicId  The delivery's public id.
     */
    public function failAfterError(string $publicId): void
    {
        $now = $this->now();
        $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries
            ->where('public_id', $publicId)->where('state', WebhookDeliveryState::Waiting->value)->update([
                'state' => WebhookDeliveryState::Failed->value,
                'next_attempt_at' => null,
                'updated_at' => $now,
            ]));
    }

    /**
     * A delivery as its subscription may now be sent it: with the hook's facts left out of what is kept
     * and sent when the subscription no longer carries personal data. The body is written again from its
     * declaration, so every send after that is the same bytes, and the facts are no longer kept.
     *
     * @param  WebhookDeliveryRecord  $delivery  The delivery.
     * @return WebhookDeliveryRecord The delivery, its body without facts.
     *
     * @throws \JsonException When the stored body is not JSON.
     */
    public function withoutFacts(WebhookDeliveryRecord $delivery): WebhookDeliveryRecord
    {
        $sent = HookDelivery::fromBody($delivery->body);
        if ($sent->facts === null) {
            return $delivery;
        }
        $without = new HookDelivery($sent->id, $sent->name, $sent->version, $sent->happenedAt, $sent->ids, $sent->changedFields, null);
        $body = json_encode((object) $this->writer->fields($without, Caller::nobody()), AnswerWriter::JSON_FLAGS);
        $now = $this->now();
        $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries->where('id', $delivery->rowId)->update([
            'body' => $body,
            'updated_at' => $now,
        ]));

        return new WebhookDeliveryRecord(
            $delivery->rowId, $delivery->publicId, $delivery->subscriptionRowId, $delivery->subscriptionId, $delivery->hookId, $delivery->hookName,
            $delivery->state, $delivery->attempts, $delivery->lastAttemptAt, $delivery->nextAttemptAt, $delivery->lastStatus, $body,
        );
    }

    /**
     * Remove the deliveries that are not waiting and last changed before a moment, but for each
     * subscription's newest delivery taken, which is what says when it last had one.
     *
     * @param  \DateTimeImmutable  $before  The moment; a delivery changed at it or later stays.
     * @return int How many went.
     */
    public function purge(\DateTimeImmutable $before): int
    {
        $cutoff = CarbonImmutable::instance($before)->utc()->format(self::MOMENT_FORMAT);

        return $this->store->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries
            ->where('state', '!=', WebhookDeliveryState::Waiting->value)->where('updated_at', '<', $cutoff)
            ->where(static function (Builder $removable): void {
                $removable->whereNull('delivered_at')->orWhereExists(static function (Builder $newer): void {
                    $newer->selectRaw('1')->from('hook_deliveries as newer')
                        ->whereColumn('newer.webhook_subscription_id', 'hook_deliveries.webhook_subscription_id')
                        ->whereNotNull('newer.delivered_at')
                        ->where(static function (Builder $later): void {
                            $later->whereColumn('newer.delivered_at', '>', 'hook_deliveries.delivered_at')
                                ->orWhere(static function (Builder $same): void {
                                    $same->whereColumn('newer.delivered_at', '=', 'hook_deliveries.delivered_at')->whereColumn('newer.id', '>', 'hook_deliveries.id');
                                });
                        });
                });
            })
            ->delete());
    }

    /**
     * When each subscription last had a delivery taken.
     *
     * @param  list<int>  $subscriptionRowIds  The subscriptions' row keys.
     * @return array<int, \DateTimeImmutable> By row key; a subscription with none taken is left out.
     */
    public function lastDeliveredAt(array $subscriptionRowIds): array
    {
        if ($subscriptionRowIds === []) {
            return [];
        }
        $rows = $this->store->table(WorkingTable::HookDeliveries)
            ->whereIn('webhook_subscription_id', $subscriptionRowIds)->whereNotNull('delivered_at')
            ->groupBy('webhook_subscription_id')->selectRaw('webhook_subscription_id, max(delivered_at) as last')->get();
        $last = [];
        foreach ($rows as $row) {
            $last[(int) $row->webhook_subscription_id] = CarbonImmutable::parse((string) $row->last)->utc()->toDateTimeImmutable();
        }

        return $last;
    }

    /**
     * The query of every delivery a filter keeps, the newest first: the list pages it, and a delivery's place
     * is read from it.
     *
     * @param  WebhookDeliveryFilter  $filter  Which deliveries.
     */
    private function listQuery(WebhookDeliveryFilter $filter): Builder
    {
        $query = $this->read();
        if ($filter->subscriptionId !== null) {
            $subscriptionId = $filter->subscriptionId;
            $query->whereIn('webhook_subscription_id', static fn (Builder $subscriptions): Builder => $subscriptions->from('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId));
        }
        if ($filter->state !== null) {
            $query->where('state', $filter->state->value);
        }
        if ($filter->hookName !== null) {
            $query->where('hook_name', $filter->hookName->value);
        }

        return $query->orderByDesc('id');
    }

    /**
     * The table, read with each delivery's public ids beside it.
     */
    private function read(): Builder
    {
        return $this->store->table(WorkingTable::HookDeliveries)->select(self::COLUMNS)
            ->selectSub(static fn (Builder $subscriptions): Builder => $subscriptions->from('webhook_subscriptions')->select('public_id')->whereColumn('webhook_subscriptions.id', 'hook_deliveries.webhook_subscription_id'), 'subscription_public_id')
            ->selectSub(static fn (Builder $outbox): Builder => $outbox->from('hook_outbox')->select('public_id')->whereColumn('hook_outbox.id', 'hook_deliveries.hook_outbox_id'), 'hook_public_id');
    }

    /**
     * A delivery from its row.
     *
     * @param  object  $row  The row, as {@see read()} reads it.
     */
    private static function record(object $row): WebhookDeliveryRecord
    {
        return new WebhookDeliveryRecord(
            (int) ($row->id ?? 0),
            (string) ($row->public_id ?? ''),
            (int) ($row->webhook_subscription_id ?? 0),
            (string) ($row->subscription_public_id ?? ''),
            (string) ($row->hook_public_id ?? ''),
            HookName::from((string) ($row->hook_name ?? '')),
            WebhookDeliveryState::from((string) ($row->state ?? '')),
            (int) ($row->attempts ?? 0),
            self::moment($row, 'last_attempt_at'),
            self::moment($row, 'next_attempt_at'),
            isset($row->last_status) ? (int) $row->last_status : null,
            (string) ($row->body ?? ''),
        );
    }

    /**
     * A nullable moment column's value.
     *
     * @param  object  $row  The row, as the query builder reads it.
     * @param  string  $column  The column.
     */
    private static function moment(object $row, string $column): ?\DateTimeImmutable
    {
        $value = $row->{$column} ?? null;

        return is_string($value) ? CarbonImmutable::parse($value)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * The time now, as the database is given it.
     */
    private function now(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);
    }
}
