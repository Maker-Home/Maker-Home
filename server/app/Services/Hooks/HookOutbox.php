<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Hooks\HookAnnouncement;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The hook outbox (docs/design.md INT-7, D154): one row for each hook announced, written in the
 * transaction of the change behind it, and read back, locked, by the job that fans it out once.
 *
 * Once a hook is fanned out its row is needed only by the deliveries made from it, which name it, so a
 * row fanned out that no delivery names any more is purged. A row not yet fanned out never is.
 */
final readonly class HookOutbox
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How the payload's parts are written as JSON. */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep one hook, in the caller's transaction.
     *
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \JsonException When the payload cannot be written as JSON.
     */
    public function record(HookAnnouncement $hook): void
    {
        $row = [
            'public_id' => $hook->hookId->value,
            'name' => $hook->name->value,
            'version' => $hook->version,
            'happened_at' => $hook->happenedAt->format(self::MOMENT_FORMAT),
            'ids' => json_encode((object) $hook->ids, self::JSON_FLAGS),
            'changed_fields' => json_encode($hook->changedFields, self::JSON_FLAGS),
            'details' => json_encode((object) $hook->details, self::JSON_FLAGS),
            'request_id' => $hook->requestId,
            'caused_by_person' => $hook->causedByPersonId,
            'caused_by_integration_key' => $hook->causedByIntegrationKeyId,
            'frontend_key' => $hook->frontendKeyId,
            'frontend_origin' => $hook->frontendOrigin,
            'fanned_out_at' => null,
            'created_at' => CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT),
        ];
        $this->store->write(WorkingTable::HookOutbox, static fn (Builder $outbox): bool => $outbox->insert($row));
    }

    /**
     * A hook still to be fanned out, locked until the caller's transaction ends, so that two runs of its
     * job cannot both fan it out.
     *
     * @param  string  $hookId  The hook's public id.
     * @return ?array{rowId: int, hook: HookAnnouncement} Null when there is no such hook, or it has been fanned out.
     *
     * @throws \JsonException When a stored part is not JSON.
     * @throws \LogicException When the caller has no transaction open.
     */
    public function lockForFanOut(string $hookId): ?array
    {
        $row = $this->store->table(WorkingTable::HookOutbox)->where('public_id', $hookId)->lockForUpdate()->first();
        if ($row === null || $row->fanned_out_at !== null) {
            return null;
        }

        return ['rowId' => (int) $row->id, 'hook' => $this->announcement($row)];
    }

    /**
     * Mark a hook fanned out, in the transaction that fanned it out.
     *
     * @param  int  $rowId  The hook's row key.
     */
    public function markFannedOut(int $rowId): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);
        $this->store->write(WorkingTable::HookOutbox, static fn (Builder $outbox): int => $outbox->where('id', $rowId)->update(['fanned_out_at' => $now]));
    }

    /**
     * Remove the hooks that have been fanned out and that no delivery names.
     *
     * @return int How many went.
     */
    public function purgeFannedOut(): int
    {
        return $this->store->write(WorkingTable::HookOutbox, static fn (Builder $outbox): int => $outbox->whereNotNull('fanned_out_at')
            ->whereNotExists(static fn (Builder $deliveries): Builder => $deliveries->from(WorkingTable::HookDeliveries->value)->select('id')->whereColumn('hook_deliveries.hook_outbox_id', 'hook_outbox.id'))
            ->delete());
    }

    /**
     * The hook a row holds.
     *
     * @param  object  $row  The row, as the query builder reads it.
     *
     * @throws \JsonException When a stored part is not JSON.
     * @throws \LogicException When the row holds what this class never writes.
     */
    private function announcement(object $row): HookAnnouncement
    {
        $hookId = PublicId::fromText((string) ($row->public_id ?? ''));
        $ids = json_decode((string) ($row->ids ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $changed = json_decode((string) ($row->changed_fields ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $facts = json_decode((string) ($row->details ?? ''), true, 512, JSON_THROW_ON_ERROR);
        if ($hookId instanceof Refusal || ! is_array($ids) || ! is_array($changed) || ! is_array($facts)) {
            throw new \LogicException('The outbox holds a row it did not write.');
        }

        /**
         * @var array<string, string> $ids
         * @var list<string> $changed
         * @var array<string, string|int|bool|null> $facts
         */
        return new HookAnnouncement(
            $hookId,
            HookName::from((string) ($row->name ?? '')),
            (int) ($row->version ?? 0),
            CarbonImmutable::parse((string) ($row->happened_at ?? ''))->utc()->toDateTimeImmutable(),
            $ids,
            $changed,
            $facts,
            self::text($row, 'request_id'),
            self::text($row, 'caused_by_person'),
            self::text($row, 'caused_by_integration_key'),
            self::text($row, 'frontend_key'),
            self::text($row, 'frontend_origin'),
        );
    }

    /**
     * A nullable text column's value.
     *
     * @param  object  $row  The row, as the query builder reads it.
     * @param  string  $column  The column.
     */
    private static function text(object $row, string $column): ?string
    {
        $value = $row->{$column} ?? null;

        return is_string($value) ? $value : null;
    }
}
