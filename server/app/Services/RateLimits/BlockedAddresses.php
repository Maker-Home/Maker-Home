<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Models\RateLimits\BlockedAddress;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The blocked addresses (docs/design.md SEC-7, SEC-29, SEC-63): the one place they are made, found,
 * listed and lifted.
 *
 * A block holds from when it is made until its end, if it has one; lifting it ends it now. Only a block
 * that holds is found, listed or lifted: one that has ended is history, read in the audit trail. The
 * blocks that hold are a short list read whole once for each request ({@see BlockedRangesMemo}) and
 * matched in code, so the check costs one small query however many steps ask.
 */
final readonly class BlockedAddresses
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list.
     * @param  KeyColumns  $keyColumns  Whether a block keeps the integration key that made it yet.
     * @param  BlockedRangesMemo  $memo  Keeps the blocks read for the request or the job.
     */
    public function __construct(
        private ClockInterface $clock,
        private CursorPager $pager,
        private KeyColumns $keyColumns,
        private BlockedRangesMemo $memo,
    ) {}

    /**
     * The first of some addresses that a block holding now holds, if one is: the address a refusal is
     * counted against.
     *
     * While the table's migration is pending nothing is blocked, so the server still answers.
     *
     * @param  list<IpAddress>  $addresses  The addresses a request came from.
     */
    public function blocked(array $addresses): ?IpAddress
    {
        if ($addresses === []) {
            return null;
        }
        $now = CarbonImmutable::instance($this->clock->now());
        $ranges = [];
        foreach ($this->memo->remember($this->readRanges(...)) as [$range, $endsAt]) {
            if ($endsAt === null || $endsAt->greaterThan($now)) {
                $ranges[] = $range;
            }
        }
        foreach ($addresses as $address) {
            foreach ($ranges as $range) {
                if ($range->contains($address)) {
                    return $address;
                }
            }
        }

        return null;
    }

    /**
     * Each block that holds now, with its end; none while the table's migration is pending.
     *
     * @return list<array{0: IpRange, 1: ?CarbonImmutable}>
     *
     * @throws QueryException When the table cannot be read for any other reason.
     */
    private function readRanges(): array
    {
        try {
            $blocks = $this->holding()->get();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return [];
            }

            throw $exception;
        }
        $ranges = [];
        foreach ($blocks as $block) {
            $range = IpRange::parse($block->range);
            if ($range !== null) {
                $ranges[] = [$range, $block->ends_at];
            }
        }

        return $ranges;
    }

    /**
     * Block an address or a range. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  IpRange  $range  What to block.
     * @param  string  $reason  Why, as the person wrote it.
     * @param  ?\DateTimeImmutable  $endsAt  When it lifts by itself; null to hold until lifted.
     * @param  ActedBy  $by  Who blocks it: a person, or an integration key.
     *
     * @throws \LogicException When nobody blocks it, or a key blocks it before the column that keeps the key
     *                         is there: the operation's guard was not asked.
     */
    public function block(IpRange $range, string $reason, ?\DateTimeImmutable $endsAt, ActedBy $by): BlockedAddress
    {
        $keyKept = $this->keyColumns->isThere('blocked_addresses.blocked_by_integration_key_id');
        if ($by->isSystem() || ($by->isKey() && ! $keyKept)) {
            throw new \LogicException('A block is made by a person, or by a key once blocked_addresses.blocked_by_integration_key_id is there.');
        }
        $block = new BlockedAddress([
            'range' => $range->text(),
            'reason' => $reason,
            'blocked_by_person' => $by->person?->public_id,
            ...($keyKept ? ['blocked_by_integration_key_id' => $by->key?->id] : []),
            'ends_at' => $endsAt,
        ]);
        $block->save();

        return $block;
    }

    /**
     * A block that holds, by its public id.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?BlockedAddress
    {
        return $this->holding()->where('public_id', $publicId)->first();
    }

    /**
     * Lift a block now. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  BlockedAddress  $block  A block that holds.
     */
    public function lift(BlockedAddress $block): void
    {
        $block->ends_at = CarbonImmutable::instance($this->clock->now())->utc();
        $block->save();
    }

    /**
     * One page of the blocks that hold, the newest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<BlockedAddress>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->holding()->orderByDesc('id');

        /** @var Page<BlockedAddress>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The blocks that hold now.
     *
     * @return Builder<BlockedAddress>
     */
    private function holding(): Builder
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format(BlockedAddress::MOMENT_FORMAT);

        return BlockedAddress::query()->where(static function (Builder $query) use ($now): void {
            $query->whereNull('ends_at')->orWhere('ends_at', '>', $now);
        });
    }
}
