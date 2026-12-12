<?php

declare(strict_types=1);

namespace Tests\Unit\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\HoldingLimitType;
use App\Models\Broadcasts\Broadcast;
use App\Support\Broadcasts\BroadcastRecipient;
use App\Support\Permissions\GrantLimit;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * A broadcast's status worked out from its moments, its channels in their fixed order, the limits it is under,
 * and how a destination is written as a recipient (docs/design.md MSG-4, MSG-7, PRM-5).
 */
final class BroadcastValuesTest extends TestCase
{
    public function test_its_status_follows_its_moments(): void
    {
        $broadcast = new Broadcast;
        $this->assertSame(BroadcastStatus::Draft, $broadcast->status());
        $broadcast->send_at = CarbonImmutable::now();
        $this->assertSame(BroadcastStatus::Scheduled, $broadcast->status());
        $broadcast->started_at = CarbonImmutable::now();
        $this->assertSame(BroadcastStatus::Sending, $broadcast->status());
        $broadcast->canceled_at = CarbonImmutable::now();
        $this->assertSame(BroadcastStatus::Canceled, $broadcast->status());
        $broadcast->canceled_at = null;
        $broadcast->finished_at = CarbonImmutable::now();
        $this->assertSame(BroadcastStatus::Sent, $broadcast->status());
    }

    public function test_its_channels_are_in_their_fixed_order(): void
    {
        $broadcast = new Broadcast;
        $broadcast->by_email = false;
        $broadcast->by_text = true;
        $broadcast->by_chat_channel = true;

        $this->assertSame([BroadcastChannel::Text, BroadcastChannel::ChatChannel], $broadcast->channels());
    }

    public function test_it_is_under_the_limits_only_where_every_list_is_and_it_has_one(): void
    {
        $limit = static fn (string $listId): GrantLimit => new GrantLimit(HoldingLimitType::MailingList, $listId);
        $broadcast = new Broadcast;

        try {
            $broadcast->isUnderLimits([$limit('a')]);
            $this->fail('A broadcast whose lists were not read is not asked about its limits.');
        } catch (\LogicException) {
            $broadcast->knowLists([]);
        }
        $this->assertFalse($broadcast->isUnderLimits([$limit('a')]), 'A broadcast to no list is under no limit.');
        $broadcast->knowLists(['a', 'b']);
        $this->assertFalse($broadcast->isUnderLimits([$limit('a')]));
        $this->assertTrue($broadcast->isUnderLimits([$limit('a'), $limit('b')]));
    }

    public function test_a_shared_place_is_written_with_its_transport_and_read_back_as_its_name(): void
    {
        $one = BroadcastRecipient::destination(7, 'news:today');
        $other = BroadcastRecipient::destination(8, 'news:today');

        $this->assertNotSame($one->destination, $other->destination, 'One name at two transports is two destinations.');
        $this->assertSame('news:today', $one->where());
        $this->assertSame('someone@example.org', (new BroadcastRecipient(BroadcastChannel::Email, 'someone@example.org', null, null))->where());
    }
}
