<?php

declare(strict_types=1);

namespace Tests\Unit\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Enums\Blasts\BlastStatus;
use App\Enums\Catalogue\HoldingLimitType;
use App\Models\Blasts\Blast;
use App\Support\Blasts\BlastRecipient;
use App\Support\Permissions\HoldingLimit;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * A blast's status worked out from its moments, its channels in their fixed order, the limits it is under,
 * and how a shared place is written as a recipient (docs/design.md MSG-4, MSG-7, PRM-5).
 */
final class BlastValuesTest extends TestCase
{
    public function test_its_status_follows_its_moments(): void
    {
        $blast = new Blast;
        $this->assertSame(BlastStatus::Draft, $blast->status());
        $blast->send_at = CarbonImmutable::now();
        $this->assertSame(BlastStatus::Scheduled, $blast->status());
        $blast->started_at = CarbonImmutable::now();
        $this->assertSame(BlastStatus::Sending, $blast->status());
        $blast->canceled_at = CarbonImmutable::now();
        $this->assertSame(BlastStatus::Canceled, $blast->status());
        $blast->canceled_at = null;
        $blast->finished_at = CarbonImmutable::now();
        $this->assertSame(BlastStatus::Sent, $blast->status());
    }

    public function test_its_channels_are_in_their_fixed_order(): void
    {
        $blast = new Blast;
        $blast->by_email = false;
        $blast->by_text = true;
        $blast->by_chat_channel = true;

        $this->assertSame([BlastChannel::Text, BlastChannel::ChatChannel], $blast->channels());
    }

    public function test_it_is_under_the_limits_only_where_every_list_is_and_it_has_one(): void
    {
        $limit = static fn (string $listId): HoldingLimit => new HoldingLimit(HoldingLimitType::MailingList, $listId);
        $blast = new Blast;

        try {
            $blast->isUnderLimits([$limit('a')]);
            $this->fail('A blast whose lists were not read is not asked about its limits.');
        } catch (\LogicException) {
            $blast->knowLists([]);
        }
        $this->assertFalse($blast->isUnderLimits([$limit('a')]), 'A blast to no list is under no limit.');
        $blast->knowLists(['a', 'b']);
        $this->assertFalse($blast->isUnderLimits([$limit('a')]));
        $this->assertTrue($blast->isUnderLimits([$limit('a'), $limit('b')]));
    }

    public function test_a_shared_place_is_written_with_its_transport_and_read_back_as_its_name(): void
    {
        $one = BlastRecipient::place(7, 'news:today');
        $other = BlastRecipient::place(8, 'news:today');

        $this->assertNotSame($one->destination, $other->destination, 'One name at two transports is two places.');
        $this->assertSame('news:today', $one->where());
        $this->assertSame('someone@example.org', (new BlastRecipient(BlastChannel::Email, 'someone@example.org', null, null))->where());
    }
}
