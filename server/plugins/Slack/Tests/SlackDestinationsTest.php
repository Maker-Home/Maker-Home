<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\Slack\SlackChannels;
use Tests\Support\Integrations\MovingClock;

/**
 * The Slack plugin lists the channels a post may go to (docs/design.md MSG-12, SLK-1): those the app sees,
 * public and private, by `conversations.list` page after page, at most ten pages, saying where Slack holds
 * more. Slack out of reach, or too slow to list them within the seconds one call may take, is a time-out,
 * and Slack refusing is unavailable. What Slack answered is kept for a minute; a refusal is not kept.
 */
final class SlackDestinationsTest extends TestCase
{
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
     * Every channel the app sees is listed from the pages of conversations.list, public and private, each by Slack's name.
     */
    public function test_every_channel_the_app_sees_is_listed_from_the_pages_of_conversations_list(): void
    {
        $listed = $this->harness->transport()->listDestinations();

        $this->assertEquals(new MessageDestinationList([
            new MessageDestination(RecordedSlack::GENERAL, 'general', false, SlackChannels::PURPOSE_MOST),
            new MessageDestination(RecordedSlack::CHANNEL, 'workshop', false, SlackChannels::PURPOSE_MOST),
            new MessageDestination(RecordedSlack::OTHER_CHANNEL, 'outside', false, SlackChannels::PURPOSE_MOST),
            new MessageDestination(RecordedSlack::SHARED, 'partners', false, SlackChannels::PURPOSE_MOST),
            new MessageDestination(RecordedSlack::PRIVATE, 'admins', true, SlackChannels::PURPOSE_MOST),
        ], false), $listed);
        $calls = $this->harness->slack->requestsTo('conversations.list');
        $this->assertSame([null, RecordedSlack::SECOND_PAGE], array_map(static fn (Request $call): mixed => $call->data()['cursor'] ?? null, $calls));
        $this->assertTrue($calls[0]->isForm());
    }

    /**
     * A workspace with more channels than ten pages hold is read to its tenth page and says it holds more.
     */
    public function test_a_workspace_with_more_than_ten_pages_is_read_to_its_tenth_and_says_it_holds_more(): void
    {
        $this->harness->slack->endlessChannels = true;

        $listed = $this->harness->transport()->listDestinations();

        $this->assertInstanceOf(MessageDestinationList::class, $listed);
        $this->assertTrue($listed->more);
        $this->assertCount(5, $listed->destinations);
        $this->assertCount(SlackChannels::LISTED_PAGES, $this->harness->slack->requestsTo('conversations.list'));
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
        $this->harness->slack->methodErrors['conversations.list'] = 'missing_scope';

        $refused = $this->harness->transport()->listDestinations();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertStringNotContainsString(RecordedSlack::TOKEN, print_r($refused, true));
    }

    /**
     * Two listings within the minute ask Slack once.
     */
    public function test_two_listings_within_the_minute_ask_slack_once(): void
    {
        $first = $this->harness->transport()->listDestinations();
        $second = $this->harness->transport()->listDestinations();

        $this->assertInstanceOf(MessageDestinationList::class, $first);
        $this->assertEquals($first, $second);
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.list'), 'Slack is asked once for each page.');
    }

    /**
     * A refusal is not kept, so the next listing asks Slack again.
     */
    public function test_a_refusal_is_not_kept_and_the_next_listing_asks_slack_again(): void
    {
        $this->harness->slack->methodErrors['conversations.list'] = 'ratelimited';
        $refused = $this->harness->transport()->listDestinations();
        unset($this->harness->slack->methodErrors['conversations.list']);

        $again = $this->harness->transport()->listDestinations();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertInstanceOf(MessageDestinationList::class, $again);
        $this->assertCount(5, $again->destinations);
        $this->assertCount(3, $this->harness->slack->requestsTo('conversations.list'));
    }

    /**
     * Slack too slow to list every page within the seconds one call may take is a time-out, and no page is
     * asked once they have run out.
     */
    public function test_slack_too_slow_to_list_every_page_within_the_seconds_of_one_call_is_a_time_out(): void
    {
        $clock = new MovingClock(new \DateTimeImmutable('@1800000000'));
        $this->harness->clock = $clock;
        $this->harness->callSeconds = 30;
        $this->harness->slack->endlessChannels = true;
        $this->harness->slack->onRequest = static function () use ($clock): void {
            $clock->advance(20);
        };

        try {
            $this->harness->transport()->listDestinations();
            $this->fail('A time-out is thrown.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertSame('Slack did not list the channels in the time one call may take.', $timedOut->getMessage());
        }
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.list'), 'No page is asked once the time has run out.');
    }
}
