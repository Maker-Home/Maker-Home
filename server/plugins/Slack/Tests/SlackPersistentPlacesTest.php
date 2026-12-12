<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Slack\SlackApi;
use Plugins\Slack\SlackChannels;

/**
 * The Slack plugin keeps an announcement in a channel's description (docs/design.md MSG-12): it reads the
 * description by `conversations.info` and writes it by `conversations.setPurpose` then reads it back, as
 * plain text both ways, only in a channel its settings name; each of Slack's errors is answered as
 * listed; and each channel a post may go to holds 250 characters, which the kept listing keeps too.
 */
final class SlackPersistentPlacesTest extends TestCase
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
     * A read answers the description unescaped, asked by a form.
     */
    public function test_a_read_answers_the_description_unescaped(): void
    {
        $this->harness->slack->purposes[RecordedSlack::CHANNEL] = 'Open late &amp; early &lt;b&gt; &gt; c';

        $read = $this->harness->transport()->getDescription(RecordedSlack::CHANNEL);

        $this->assertSame('Open late & early <b> > c', $read);
        $this->assertTrue($this->harness->slack->requestsTo('conversations.info')[0]->isForm());
    }

    /**
     * A write sets the description escaped by JSON, then reads it back, and answers what it read.
     */
    public function test_a_write_sets_the_description_escaped_then_reads_it_back(): void
    {
        $written = $this->harness->transport()->setDescription(RecordedSlack::CHANNEL, 'Tom & Jerry <b> > c');

        $this->assertSame('Tom & Jerry <b> > c', $written);
        $this->assertSame([SlackApi::ADDRESS.'conversations.setPurpose', SlackApi::ADDRESS.'conversations.info'], array_map(static fn (Request $request): string => $request->url(), $this->harness->slack->requests()));
        $set = $this->harness->slack->requestsTo('conversations.setPurpose')[0];
        $this->assertTrue($set->isJson());
        $this->assertSame(['channel' => RecordedSlack::CHANNEL, 'purpose' => 'Tom &amp; Jerry &lt;b&gt; &gt; c'], $set->data());
        $this->assertSame('Tom &amp; Jerry &lt;b&gt; &gt; c', $this->harness->slack->purposes[RecordedSlack::CHANNEL]);
    }

    /**
     * A channel the settings do not name is refused by both calls, and Slack is asked nothing.
     */
    public function test_a_channel_the_settings_do_not_name_is_refused_with_no_call(): void
    {
        $transport = $this->harness->transport();

        $read = $transport->getDescription(RecordedSlack::PRIVATE);
        $written = $transport->setDescription(RecordedSlack::PRIVATE, 'Not to be written.');

        $this->assertInstanceOf(Refusal::class, $read);
        $this->assertInstanceOf(Refusal::class, $written);
        $this->assertSame([RefusalCode::ChannelUnsupported, RefusalCode::ChannelUnsupported], [$read->code, $written->code]);
        $this->assertSame([], $this->harness->slack->requests());
    }

    /**
     * @param  string  $method  The method Slack refuses.
     * @param  string  $error  Slack's error.
     * @param  RefusalCode  $expected  The refusal it is answered with.
     */
    #[DataProvider('purposeErrors')]
    public function test_each_error_about_a_description_is_answered_as_listed(string $method, string $error, RefusalCode $expected): void
    {
        $this->harness->slack->methodErrors[$method] = $error;
        $transport = $this->harness->transport();

        $answer = $method === 'conversations.info' ? $transport->getDescription(RecordedSlack::CHANNEL) : $transport->setDescription(RecordedSlack::CHANNEL, 'An announcement.');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($expected, $answer->code);
        $this->assertStringNotContainsString(RecordedSlack::TOKEN, print_r($answer, true));
    }

    /**
     * @return iterable<string, array{string, string, RefusalCode}>
     */
    public static function purposeErrors(): iterable
    {
        foreach (['conversations.info', 'conversations.setPurpose'] as $method) {
            foreach (['ratelimited', 'internal_error', 'fatal_error', 'service_unavailable', 'request_timeout', 'invalid_auth', 'token_revoked', 'an_error_not_documented'] as $error) {
                yield "{$method} {$error}" => [$method, $error, RefusalCode::Unavailable];
            }
            foreach (['not_in_channel', 'is_archived', 'channel_not_found', 'method_not_supported_for_channel_type', 'user_is_restricted', 'too_long', 'missing_scope', 'no_permission'] as $error) {
                yield "{$method} {$error}" => [$method, $error, RefusalCode::ChannelUnsupported];
            }
        }
    }

    /**
     * Each channel a post may go to holds 250 characters, and a channel listed for its members holds none.
     */
    public function test_each_channel_a_post_may_go_to_holds_250_characters_and_a_channel_it_keeps_holds_none(): void
    {
        $transport = $this->harness->transport();

        $posts = $transport->listDestinations();
        $kept = $transport->listChatChannels(null);

        $this->assertIsArray($posts);
        $this->assertSame([SlackChannels::PURPOSE_MOST, SlackChannels::PURPOSE_MOST], array_map(static fn (MessageDestination $place): ?int => $place->descriptionMaxLength, $posts));
        $this->assertSame(250, SlackChannels::PURPOSE_MOST);
        $this->assertInstanceOf(MessageDestinationPage::class, $kept);
        $this->assertSame([null, null], array_map(static fn (MessageDestination $place): ?int => $place->descriptionMaxLength, $kept->destinations));
    }

    /**
     * A listing kept in the shape before the most was kept is not believed, so Slack is asked again.
     */
    public function test_a_kept_listing_of_the_old_shape_is_asked_again(): void
    {
        $key = 'postPlaces:'.hash('sha256', RecordedSlack::CHANNEL.','.RecordedSlack::OTHER_CHANNEL);
        $this->harness->cache->put($key, (string) json_encode([[RecordedSlack::CHANNEL, 'workshop', false], [RecordedSlack::OTHER_CHANNEL, 'outside', false]]), 60);

        $places = $this->harness->transport()->listDestinations();

        $this->assertIsArray($places);
        $this->assertSame([SlackChannels::PURPOSE_MOST, SlackChannels::PURPOSE_MOST], array_map(static fn (MessageDestination $place): ?int => $place->descriptionMaxLength, $places));
        $this->assertCount(2, $this->harness->slack->requestsTo('conversations.info'));
        $this->assertSame([RecordedSlack::CHANNEL, 'workshop', false, SlackChannels::PURPOSE_MOST], json_decode((string) $this->harness->cache->get($key), true)[0], 'The listing is kept again in its new shape.');
    }
}
