<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\Slack\SlackChannels;
use Tests\Support\Integrations\MovingClock;

/**
 * The Slack plugin lists the channels a post may go to (docs/design.md MSG-12, SLK-1): those its settings
 * name, each by the name `conversations.info` gives it. A channel Slack does not know is left out and
 * logged once each time Slack is asked; Slack out of reach, or too slow to name them all within the seconds
 * one call may take, is a time-out, and Slack refusing is unavailable. What Slack answered is kept for a
 * minute under the channels set; a refusal is not kept.
 */
final class SlackDestinationsTest extends TestCase
{
    /** A channel's id that Slack does not know. */
    private const string UNKNOWN = 'C0000GONEXX';

    /** The plugin's world, fresh for each test. */
    private SlackHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SlackHarness;
    }

    /**
     * Each channel set is named by Slack in the order set, and one Slack does not know is left out and logged once.
     */
    public function test_each_channel_set_is_named_by_slack_in_the_order_set_and_one_slack_does_not_know_is_left_out_and_logged_once(): void
    {
        $transport = $this->harness->transport(['channels' => RecordedSlack::PRIVATE.', '.self::UNKNOWN.', '.RecordedSlack::CHANNEL]);

        $places = $transport->listDestinations();

        $this->assertEquals([new MessageDestination(RecordedSlack::PRIVATE, 'admins', true, SlackChannels::PURPOSE_MOST), new MessageDestination(RecordedSlack::CHANNEL, 'workshop', false, SlackChannels::PURPOSE_MOST)], $places);
        $calls = $this->harness->slack->requestsTo('conversations.info');
        $this->assertSame([RecordedSlack::PRIVATE, self::UNKNOWN, RecordedSlack::CHANNEL], array_map(static fn (Request $call): mixed => $call->data()['channel'] ?? null, $calls));
        $this->assertTrue($calls[0]->isForm());
        $warnings = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
        $this->assertCount(1, $warnings);
        $this->assertSame([self::UNKNOWN], $warnings[0]['context']['channels']);
        $this->assertStringNotContainsString(RecordedSlack::TOKEN, print_r($this->harness->log->entries(), true));
    }

    /**
     * No channel set lists none and asks Slack nothing.
     */
    public function test_no_channel_set_lists_none_and_asks_slack_nothing(): void
    {
        $places = $this->harness->transport(['channels' => null])->listDestinations();

        $this->assertSame([], $places);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * Slack out of reach is a time-out, Slack refusing is unavailable, and neither names the token.
     */
    public function test_slack_out_of_reach_is_a_time_out_and_slack_refusing_is_unavailable_and_neither_names_the_token(): void
    {
        $this->harness->slack->unreachable = true;
        try {
            $this->harness->transport()->listDestinations();
            $this->fail('A time-out is thrown.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertStringNotContainsString(RecordedSlack::TOKEN, $timedOut->getMessage());
        }
        $this->harness->slack->unreachable = false;
        $this->harness->slack->methodErrors['conversations.info'] = 'missing_scope';

        $refused = $this->harness->transport()->listDestinations();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertStringNotContainsString(RecordedSlack::TOKEN, print_r($refused, true));
    }

    /**
     * Two listings within the minute ask Slack once, and log an unknown channel once.
     */
    public function test_two_listings_within_the_minute_ask_slack_once_and_log_an_unknown_channel_once(): void
    {
        $changes = ['channels' => RecordedSlack::CHANNEL.', '.self::UNKNOWN];

        $first = $this->harness->transport($changes)->listDestinations();
        $second = $this->harness->transport($changes)->listDestinations();

        $this->assertEquals([new MessageDestination(RecordedSlack::CHANNEL, 'workshop', false, SlackChannels::PURPOSE_MOST)], $first);
        $this->assertEquals($first, $second);
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.info'), 'Slack is asked once for each channel.');
        $this->assertCount(1, $this->harness->log->messages('warning'));
    }

    /**
     * A changed setting of channels asks Slack again.
     */
    public function test_a_changed_setting_of_channels_asks_slack_again(): void
    {
        $this->harness->transport(['channels' => RecordedSlack::CHANNEL])->listDestinations();

        $changed = $this->harness->transport(['channels' => RecordedSlack::CHANNEL.', '.RecordedSlack::PRIVATE])->listDestinations();

        $this->assertEquals([new MessageDestination(RecordedSlack::CHANNEL, 'workshop', false, SlackChannels::PURPOSE_MOST), new MessageDestination(RecordedSlack::PRIVATE, 'admins', true, SlackChannels::PURPOSE_MOST)], $changed);
        $this->assertCount(3, $this->harness->slack->requestsTo('conversations.info'));
    }

    /**
     * A refusal is not kept, so the next listing asks Slack again.
     */
    public function test_a_refusal_is_not_kept_and_the_next_listing_asks_slack_again(): void
    {
        $this->harness->slack->methodErrors['conversations.info'] = 'ratelimited';
        $refused = $this->harness->transport()->listDestinations();
        unset($this->harness->slack->methodErrors['conversations.info']);

        $again = $this->harness->transport()->listDestinations();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertIsArray($again);
        $this->assertCount(2, $again);
        $this->assertCount(3, $this->harness->slack->requestsTo('conversations.info'));
    }

    /**
     * Slack too slow to name every channel within the seconds one call may take is a time-out, and no
     * channel is asked once they have run out.
     */
    public function test_slack_too_slow_to_name_every_channel_within_the_seconds_of_one_call_is_a_time_out(): void
    {
        $clock = new MovingClock(new \DateTimeImmutable('@1800000000'));
        $this->harness->clock = $clock;
        $this->harness->callSeconds = 30;
        $this->harness->slack->onRequest = static function () use ($clock): void {
            $clock->advance(20);
        };

        try {
            $this->harness->transport(['channels' => RecordedSlack::CHANNEL.', '.RecordedSlack::PRIVATE.', '.RecordedSlack::OTHER_CHANNEL])->listDestinations();
            $this->fail('A time-out is thrown.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertSame('Slack did not name the channels in the time one call may take.', $timedOut->getMessage());
        }
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.info'), 'No channel is asked once the time has run out.');
    }
}
