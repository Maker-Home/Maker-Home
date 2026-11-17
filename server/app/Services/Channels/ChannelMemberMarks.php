<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Enums\Channels\ChannelChange;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * What an automatic channel's runs know of its members (docs/design.md SLK-4, D154): the working tables
 * `automatic_channel_additions` and `automatic_channel_refusals`, and the one way each is read and
 * written. Every row names the channel and the person by their row keys, and nothing is inferred from a
 * time.
 *
 * An addition says that a run found a qualifying person in the channel, or added them, by their account
 * there: a person with an addition who is no longer in the channel left by choice and is not put back.
 * It is deleted when they stop qualifying. A refusal says the chat service did not allow a person to be
 * added or removed: the role was told of it once, and it is deleted once the change is no longer wanted,
 * or was made by hand.
 */
final readonly class ChannelMemberMarks
{
    /** How a moment is written. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /** The most values one statement carries. */
    private const int CHUNK = 1000;

    /**
     * @param  WorkingStore  $store  Writes the tables.
     * @param  ClockInterface  $clock  When a row is made.
     * @param  PublicIdGenerator  $ids  Each row's own id.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * The people with an addition in a channel, each with the account it was made for.
     *
     * @param  int  $channelKey  The channel's row key.
     * @return array<int, string> The account, by the person's row key.
     */
    public function additions(int $channelKey): array
    {
        $found = [];
        foreach ($this->store->table(WorkingTable::AutomaticChannelAdditions)->where('automatic_channel_id', $channelKey)->orderBy('id')->get(['person_id', 'account']) as $row) {
            $found[(int) $row->person_id] = (string) $row->account;
        }

        return $found;
    }

    /**
     * Record additions for people in a channel; a person with one keeps theirs.
     *
     * @param  int  $channelKey  The channel's row key.
     * @param  array<int, string>  $accounts  The account of each, by the person's row key.
     */
    public function recordAdditions(int $channelKey, array $accounts): void
    {
        $now = $this->now();
        foreach (array_chunk($accounts, self::CHUNK, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $personKey => $account) {
                $rows[] = ['public_id' => $this->ids->next()->value, 'automatic_channel_id' => $channelKey, 'person_id' => $personKey, 'account' => $account, 'added_at' => $now];
            }
            $this->store->write(WorkingTable::AutomaticChannelAdditions, static fn (Builder $table): int => $table->insertOrIgnore($rows));
        }
    }

    /**
     * Forget the additions of people in a channel.
     *
     * @param  int  $channelKey  The channel's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     */
    public function forgetAdditions(int $channelKey, array $personKeys): void
    {
        foreach (array_chunk($personKeys, self::CHUNK) as $chunk) {
            $this->store->write(WorkingTable::AutomaticChannelAdditions, static fn (Builder $table): int => $table->where('automatic_channel_id', $channelKey)->whereIn('person_id', $chunk)->delete());
        }
    }

    /**
     * The people a change was refused for in a channel, each with when it was first refused.
     *
     * @param  int  $channelKey  The channel's row key.
     * @param  ChannelChange  $change  The change.
     * @return array<int, CarbonImmutable> When, by the person's row key.
     */
    public function refusals(int $channelKey, ChannelChange $change): array
    {
        $found = [];
        foreach ($this->store->table(WorkingTable::AutomaticChannelRefusals)->where('automatic_channel_id', $channelKey)->where('change', $change->value)->orderBy('id')->get(['person_id', 'created_at']) as $row) {
            $found[(int) $row->person_id] = CarbonImmutable::parse((string) $row->created_at);
        }

        return $found;
    }

    /**
     * Record that a change was refused for a person in a channel, unless it is recorded already.
     *
     * @param  int  $channelKey  The channel's row key.
     * @param  int  $personKey  The person's row key.
     * @param  ChannelChange  $change  The change.
     * @return bool Whether it is newly recorded, so the role is told of it.
     */
    public function recordRefusal(int $channelKey, int $personKey, ChannelChange $change): bool
    {
        $now = $this->now();
        $id = $this->ids->next()->value;

        return $this->store->write(WorkingTable::AutomaticChannelRefusals, static fn (Builder $table): int => $table->insertOrIgnore([
            'public_id' => $id,
            'automatic_channel_id' => $channelKey,
            'person_id' => $personKey,
            'change' => $change->value,
            'created_at' => $now,
        ])) === 1;
    }

    /**
     * Forget refusals of a change for people in a channel.
     *
     * @param  int  $channelKey  The channel's row key.
     * @param  ChannelChange  $change  The change.
     * @param  list<int>  $personKeys  The people's row keys.
     */
    public function forgetRefusals(int $channelKey, ChannelChange $change, array $personKeys): void
    {
        foreach (array_chunk($personKeys, self::CHUNK) as $chunk) {
            $this->store->write(WorkingTable::AutomaticChannelRefusals, static fn (Builder $table): int => $table->where('automatic_channel_id', $channelKey)->where('change', $change->value)->whereIn('person_id', $chunk)->delete());
        }
    }

    /**
     * Forget every row of a channel, as it stops being automatic.
     *
     * @param  int  $channelKey  The channel's row key.
     */
    public function forgetChannel(int $channelKey): void
    {
        $this->store->write(WorkingTable::AutomaticChannelAdditions, static fn (Builder $table): int => $table->where('automatic_channel_id', $channelKey)->delete());
        $this->store->write(WorkingTable::AutomaticChannelRefusals, static fn (Builder $table): int => $table->where('automatic_channel_id', $channelKey)->delete());
    }

    /**
     * Move a merged person's rows to the person kept; a channel both have a row of the same type for keeps
     * the kept person's.
     *
     * @param  int  $fromKey  The row key of the person merged.
     * @param  int  $toKey  The row key of the person kept.
     */
    public function movePerson(int $fromKey, int $toKey): void
    {
        $this->store->statement(
            WorkingTable::AutomaticChannelAdditions,
            'DELETE FROM automatic_channel_additions WHERE person_id = ? AND automatic_channel_id IN (SELECT automatic_channel_id FROM automatic_channel_additions WHERE person_id = ?)',
            [$fromKey, $toKey],
        );
        $this->store->statement(WorkingTable::AutomaticChannelAdditions, 'UPDATE automatic_channel_additions SET person_id = ? WHERE person_id = ?', [$toKey, $fromKey]);
        $this->store->statement(
            WorkingTable::AutomaticChannelRefusals,
            'DELETE FROM automatic_channel_refusals WHERE person_id = ? AND (automatic_channel_id, change) IN (SELECT automatic_channel_id, change FROM automatic_channel_refusals WHERE person_id = ?)',
            [$fromKey, $toKey],
        );
        $this->store->statement(WorkingTable::AutomaticChannelRefusals, 'UPDATE automatic_channel_refusals SET person_id = ? WHERE person_id = ?', [$toKey, $fromKey]);
    }

    /**
     * Now, as the database is given it.
     */
    private function now(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT);
    }
}
