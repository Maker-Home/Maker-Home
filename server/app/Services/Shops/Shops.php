<?php

declare(strict_types=1);

namespace App\Services\Shops;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Shops\Shop;
use App\Models\Tools\Tool;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The shops (docs/design.md ACC-29, D109, D126): the one place a shop is made, renamed, retired, found
 * and listed. Who may do so is the permission function's; each change is audited.
 *
 * A shop is a name an admin types. It is retired and never deleted, and is not retired while a tool, an
 * area or a piece of hardware that is not retired names it. A retired shop is still read and listed, and
 * takes no change. Each change takes the shop's row for update, and so does every act that names a shop
 * for a new record, so a shop is not retired while a record is being given it.
 */
final readonly class Shops
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The moment a shop is retired.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a shop. The caller has its actor set.
     *
     * @param  string  $name  Its name, 1 to 100 characters.
     */
    public function create(string $name): Shop
    {
        return $this->database->transaction(static function () use ($name): Shop {
            $shop = new Shop(['name' => $name, 'retired_at' => null]);
            $shop->save();

            return $shop;
        });
    }

    /**
     * Rename a shop. A name that is the one it has writes nothing. The caller has its actor set.
     *
     * @param  Shop  $shop  The shop the path named.
     * @param  string  $name  Its new name.
     * @return Shop|Refusal The shop as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function rename(Shop $shop, string $name): Shop|Refusal
    {
        return $this->database->transaction(function () use ($shop, $name): Shop|Refusal {
            $stored = $this->locked($shop->id);
            if ($stored === null || $stored->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $stored->name = $name;
            if ($stored->isDirty()) {
                $stored->save();
            }

            return $stored;
        });
    }

    /**
     * Retire a shop now. One retired already is left as it is. The caller has its actor set.
     *
     * @param  Shop  $shop  The shop the path named.
     * @return Shop|Refusal The shop as it now stands, or a refusal with code `stillInUse` while a tool,
     *                      an area or hardware that is not retired names it.
     */
    public function retire(Shop $shop): Shop|Refusal
    {
        return $this->database->transaction(function () use ($shop): Shop|Refusal {
            $stored = $this->locked($shop->id) ?? throw new \LogicException('A shop is never deleted.');
            if ($stored->retired_at !== null) {
                return $stored;
            }
            $inUse = Tool::query()->where('shop_id', $stored->id)->whereNull('retired_at')->exists()
                || Area::query()->where('shop_id', $stored->id)->whereNull('retired_at')->exists()
                || Hardware::query()->where('shop_id', $stored->id)->whereNull('retired_at')->exists();
            if ($inUse) {
                return new Refusal(
                    RefusalCode::StillInUse,
                    'This shop still has tools, areas or hardware. Retire them or move them to another shop first.',
                    'A tool, an area or hardware that is not retired names the shop.',
                );
            }
            $stored->retired_at = CarbonImmutable::instance($this->clock->now())->utc();
            $stored->save();

            return $stored;
        });
    }

    /**
     * A shop by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function record(string $publicId): ?Shop
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? Shop::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The first shop by a name, retired or not, as the development samples find their own.
     *
     * @param  string  $name  The name exactly.
     * @return ?Shop Null where no shop has it.
     */
    public function named(string $name): ?Shop
    {
        return Shop::query()->where('name', $name)->orderBy('id')->first();
    }

    /**
     * A shop that is not retired, by its public id, taken for update until the caller's transaction ends,
     * so it is not retired while a record is given it.
     *
     * @param  string  $publicId  The public id as it arrived.
     * @return ?Shop Null for an id that names no shop, or one retired.
     */
    public function inUseForUpdate(string $publicId): ?Shop
    {
        $shop = $this->record($publicId);
        $locked = $shop === null ? null : $this->locked($shop->id);

        return $locked !== null && $locked->retired_at === null ? $locked : null;
    }

    /**
     * One page of the shops, retired ones included, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<string>  $within  Only these shops, by public id; null for every shop.
     * @return Page<Shop>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?array $within): Page|Refusal
    {
        $query = Shop::query();
        if ($within !== null) {
            $query->whereIn('public_id', $within);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderBy('name')->orderBy('id');

        /** @var Page<Shop>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The row keys of some shops, by their public ids; an id that names no shop is left out.
     *
     * @param  list<string>  $publicIds  The public ids.
     * @return list<int>
     */
    public function keysOf(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        return array_values(array_map(static fn (mixed $id): int => (int) $id, Shop::query()->whereIn('public_id', $publicIds)->pluck('id')->all()));
    }

    /**
     * A shop read again inside the transaction, locked until it ends; null when it is gone.
     *
     * @param  int  $key  Its row key.
     */
    private function locked(int $key): ?Shop
    {
        return Shop::query()->whereKey($key)->lockForUpdate()->first();
    }
}
