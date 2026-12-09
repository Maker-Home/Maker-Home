<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\ActorContext;
use App\Models\People\Person;
use App\Models\RateLimits\BlockedAddress;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\ActedBy;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The blocks are read once for a request (docs/design.md SEC-7, SEC-29): every step that asks whether an
 * address is blocked answers from one read, a block made or lifted in the request is seen at once, and a
 * block that ends by itself stops holding at its end.
 */
final class BlockedAddressesReadOnceTest extends RateLimitsTestCase
{
    public function test_the_blocks_are_read_once_and_a_block_saved_in_the_request_is_seen(): void
    {
        $blocks = $this->app->make(BlockedAddresses::class);
        $address = IpAddress::parse($this->ownAddress());
        $this->assertInstanceOf(IpAddress::class, $address);
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, 'from "blocked_addresses"')) {
                $reads++;
            }
        });

        $this->assertNull($blocks->blocked([$address]));
        $this->assertNull($blocks->blocked([$address]));
        $this->assertSame(1, $reads, 'Two asks, one read.');

        $block = $this->block($address, null);
        $this->assertSame($address, $blocks->blocked([$address]), 'A block made in the request is seen at once.');

        $this->as(static function () use ($blocks, $block): bool {
            DB::transaction(static function () use ($blocks, $block): void {
                $blocks->lift($block);
            });

            return true;
        });
        $this->assertNull($blocks->blocked([$address]), 'A block lifted in the request is seen at once.');
    }

    public function test_a_block_that_ends_by_itself_stops_holding_at_its_end(): void
    {
        $blocks = $this->app->make(BlockedAddresses::class);
        $address = IpAddress::parse($this->ownAddress());
        $this->assertInstanceOf(IpAddress::class, $address);
        $this->block($address, now()->addMinute()->toImmutable());
        $this->assertSame($address, $blocks->blocked([$address]));

        $this->travel(2)->minutes();

        $this->assertNull($blocks->blocked([$address]));
    }

    /**
     * Block an address in the process, as the operation does.
     *
     * @param  IpAddress  $address  The address.
     * @param  ?\DateTimeImmutable  $endsAt  When the block ends; null for no end.
     */
    private function block(IpAddress $address, ?\DateTimeImmutable $endsAt): BlockedAddress
    {
        $range = IpRange::parse($address->text());
        $this->assertInstanceOf(IpRange::class, $range);

        return $this->as(function () use ($range, $endsAt): BlockedAddress {
            $person = $this->app->make(PersonFixture::class)->person();

            return DB::transaction(fn (): BlockedAddress => $this->app->make(BlockedAddresses::class)->block($range, 'For the test.', $endsAt, ActedBy::person($person)));
        });
    }

    /**
     * Run some work as a person, as an operation runs.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function as(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }
}
