<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembership;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `messageTransportInterface` contract (docs/design.md INT-5): a transport's own test
 * extends it, and the transport is accepted when it passes. It carries a message on each channel it
 * declares, to a person and, where it declares it, to a destination; it keeps no answer of its own,
 * since the core records each one and hands a message over once (R101); where it declares that it finds
 * accounts it finds one by its email address and answers null for an address no account has, and for an
 * address more than one account has, so nothing is linked and an admin links by hand; where it declares
 * that it manages a chat channel's members it has those calls and answers a page of chat channels and of
 * members; where it declares that it manages chat channel descriptions it lists one with the most
 * characters its description holds, and gets and sets plain text there, a text set answered as a get
 * straight after answers it, and a text got and set back leaving the description as it was, each case
 * putting back what the description held; and its own test answers without throwing; and where it declares
 * that it receives replies it carries a message that carries a reply token, and its receiver's test uses
 * {@see MessageReplyCases}.
 */
abstract class MessageTransportInterfaceConformance extends TestCase
{
    use DetailCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->transport();
    }

    /**
     * A transport to try, ready to carry messages.
     */
    abstract protected function transport(): MessageTransportInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<MessageTransportAbility>
     */
    abstract protected function abilities(): array;

    /**
     * A person's address on a channel that the transport carries to.
     *
     * @param  MessageChannel  $channel  The channel.
     */
    abstract protected function addressOn(MessageChannel $channel): string;

    /**
     * A destination the transport carries to, where it declares it does.
     */
    abstract protected function destination(): string;

    /**
     * The email address of an account the transport finds, where it declares that it finds accounts; null
     * for one that does not.
     */
    protected function accountEmail(): ?string
    {
        return null;
    }

    /**
     * An email address more than one account has at the outside system, where the transport finds
     * accounts and its outside system can have such an address; null where it cannot.
     */
    protected function sharedAccountEmail(): ?string
    {
        return null;
    }

    /**
     * The chat channel whose description the cases get and set, where the transport manages chat channel
     * descriptions: by default the first it lists with a `descriptionMaxLength`; null where it lists none.
     */
    protected function describedChatChannel(): ?string
    {
        $transport = $this->transport();
        if (! $transport instanceof MessageDestinations) {
            return null;
        }
        $listed = $transport->listDestinations();
        foreach ($listed instanceof MessageDestinationList ? $listed->destinations : [] as $destination) {
            if ($destination->descriptionMaxLength !== null) {
                return $destination->id;
            }
        }

        return null;
    }

    public function test_an_address_more_than_one_account_has_is_answered_as_none(): void
    {
        $email = $this->sharedAccountEmail();
        if (! in_array(MessageTransportAbility::FindsAccountByEmail, $this->abilities(), true) || $email === null) {
            $this->assertNull($email, 'Only a transport that finds accounts names such an address.');

            return;
        }

        $this->assertNull($this->transport()->findAccountByEmail($email), 'An address more than one account has finds none, so nothing is tied.');
    }

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->transport()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_it_declares_at_least_one_channel_and_carries_a_message_on_each_it_declares(): void
    {
        $transport = $this->transport();
        $carried = 0;
        foreach (MessageChannel::cases() as $channel) {
            if (! in_array($channel->ability(), $this->abilities(), true)) {
                continue;
            }
            $sent = $transport->send($this->message($channel, MessageRecipient::person($this->addressOn($channel)), 'conformance-'.$channel->value));

            $this->assertInstanceOf(SentMessage::class, $sent, "It carries {$channel->value}.");
            $this->assertNotSame('', $sent->externalId);
            $carried++;
        }
        $this->assertGreaterThan(0, $carried, 'A transport carries at least one channel.');
    }

    public function test_a_transport_that_receives_replies_carries_a_message_that_carries_a_reply_token_on_each_channel_it_declares(): void
    {
        $transport = $this->transport();
        $carried = 0;
        foreach (MessageChannel::cases() as $channel) {
            if (! in_array(MessageTransportAbility::ReceivesReplies, $this->abilities(), true) || ! in_array($channel->ability(), $this->abilities(), true)) {
                continue;
            }
            $sent = $transport->send(new OutgoingMessage('conformance-reply-'.$channel->value, $channel, MessageRecipient::person($this->addressOn($channel)), 'A conformance message', 'This message may be answered.', replyToken: 'Qm9yZWFs'));

            $this->assertInstanceOf(SentMessage::class, $sent, "It carries {$channel->value} with a reply token.");
            $carried++;
        }
        $this->assertSame(in_array(MessageTransportAbility::ReceivesReplies, $this->abilities(), true), $carried > 0, 'A transport that receives replies carries a message that may be answered.');
    }

    public function test_a_transport_that_finds_accounts_finds_one_by_its_email_address_and_none_for_another(): void
    {
        $email = $this->accountEmail();
        if (! in_array(MessageTransportAbility::FindsAccountByEmail, $this->abilities(), true)) {
            $this->assertNull($email, 'Only a transport that declares it finds accounts names one.');

            return;
        }
        $this->assertNotNull($email, 'A transport that declares it finds accounts names the address of one.');
        $transport = $this->transport();

        $found = $transport->findAccountByEmail($email);
        $none = $transport->findAccountByEmail('nobody-'.bin2hex(random_bytes(4)).'@example.org');

        $this->assertIsString($found);
        $this->assertNotSame('', trim($found));
        $this->assertNull($none);
    }

    public function test_a_destination_is_carried_to_when_it_declares_it(): void
    {
        if (! in_array(MessageTransportAbility::PostsToDestinations, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $channel = $this->firstChannel();

        $sent = $this->transport()->send($this->message($channel, MessageRecipient::destination($this->destination()), 'conformance-destination'));

        $this->assertInstanceOf(SentMessage::class, $sent);
    }

    public function test_a_transport_that_posts_to_destinations_lists_the_destinations_a_post_may_go_to(): void
    {
        $transport = $this->transport();
        if (! in_array(MessageTransportAbility::PostsToDestinations, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertInstanceOf(MessageDestinations::class, $transport, 'A transport that declares it posts to destinations lists them.');

        $destinations = $transport->listDestinations();

        $this->assertInstanceOf(MessageDestinationList::class, $destinations, 'It lists the destinations, or says why it cannot.');
        $this->assertLessThanOrEqual(MessageDestinations::MOST_LISTED, count($destinations->destinations));
        $ids = array_map(static fn (MessageDestination $destination): string => $destination->id, $destinations->destinations);
        $this->assertSame(array_values(array_unique($ids)), $ids, 'Each destination is listed once.');
    }

    public function test_a_transport_that_manages_chat_channel_members_lists_its_chat_channels_and_their_members(): void
    {
        $transport = $this->transport();
        if (! in_array(MessageTransportAbility::ManagesChatChannelMembers, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertInstanceOf(ChatChannelMembership::class, $transport, 'A transport that declares it manages a chat channel\'s members has the calls for it.');

        $channels = $transport->listChatChannels(null);
        $members = $transport->listMembers($this->destination(), null);

        $this->assertInstanceOf(MessageDestinationPage::class, $channels);
        $this->assertInstanceOf(ChatChannelMemberPage::class, $members);
    }

    public function test_a_transport_lists_a_description_max_length_only_where_it_manages_chat_channel_descriptions(): void
    {
        $transport = $this->transport();
        if (in_array(MessageTransportAbility::ManagesChatChannelDescriptions, $this->abilities(), true)) {
            $this->assertInstanceOf(ChatChannelDescription::class, $transport, 'A transport that declares it manages chat channel descriptions has the calls for it.');
            $this->assertNotNull($this->describedChatChannel(), 'It lists at least one chat channel with the most characters its description holds.');

            return;
        }
        if (! in_array(MessageTransportAbility::PostsToDestinations, $this->abilities(), true) || ! $transport instanceof MessageDestinations) {
            $this->addToAssertionCount(1);

            return;
        }

        $destinations = $transport->listDestinations();

        $this->assertInstanceOf(MessageDestinationList::class, $destinations);
        $this->assertSame([], array_values(array_filter($destinations->destinations, static fn (MessageDestination $destination): bool => $destination->descriptionMaxLength !== null)), 'A transport that does not manage chat channel descriptions lists no destination with a most.');
    }

    public function test_a_write_answers_the_text_a_read_straight_after_answers(): void
    {
        $this->withDescribedChatChannel(function (ChatChannelDescription $keeper, string $channelId): void {
            $written = $keeper->setDescription($channelId, 'A conformance announcement, shown until it ends.');

            $this->assertIsString($written);
            $this->assertSame($keeper->getDescription($channelId), $written);
        });
    }

    public function test_a_text_got_and_set_back_leaves_the_description_as_it_was(): void
    {
        $this->withDescribedChatChannel(function (ChatChannelDescription $keeper, string $channelId): void {
            $this->assertIsString($keeper->setDescription($channelId, 'A conformance announcement to read back.'));
            $read = $keeper->getDescription($channelId);
            $this->assertIsString($read);

            $written = $keeper->setDescription($channelId, $read);

            $this->assertSame($read, $written);
            $this->assertSame($read, $keeper->getDescription($channelId));
        });
    }

    public function test_a_description_takes_and_answers_plain_text_both_ways(): void
    {
        $this->withDescribedChatChannel(function (ChatChannelDescription $keeper, string $channelId): void {
            $written = $keeper->setDescription($channelId, 'Tom & Jerry <b> > c');

            $this->assertSame('Tom & Jerry <b> > c', $written);
            $this->assertSame('Tom & Jerry <b> > c', $keeper->getDescription($channelId));
        });
    }

    public function test_a_description_takes_its_most_characters_of_two_byte_letters(): void
    {
        $this->withDescribedChatChannel(function (ChatChannelDescription $keeper, string $channelId, int $most): void {
            $text = str_repeat('é', $most);

            $this->assertSame($text, $keeper->setDescription($channelId, $text));
            $this->assertSame($text, $keeper->getDescription($channelId));
        });
    }

    public function test_a_chat_channel_it_does_not_list_is_refused_by_both_calls(): void
    {
        $this->withDescribedChatChannel(function (ChatChannelDescription $keeper): void {
            $unlisted = 'C'.strtoupper(bin2hex(random_bytes(5)));

            $read = $keeper->getDescription($unlisted);
            $written = $keeper->setDescription($unlisted, 'Not to be written.');

            $this->assertInstanceOf(Refusal::class, $read);
            $this->assertSame(RefusalCode::ChannelUnsupported, $read->code);
            $this->assertInstanceOf(Refusal::class, $written);
            $this->assertSame(RefusalCode::ChannelUnsupported, $written->code);
        });
    }

    /**
     * Run a case on the described chat channel, where the transport manages chat channel descriptions: the
     * description is got first, and what it held is set back at the end, whatever happened.
     *
     * @param  \Closure(ChatChannelDescription, string, int): void  $case  The case, given the transport, the chat channel and its most.
     */
    private function withDescribedChatChannel(\Closure $case): void
    {
        if (! in_array(MessageTransportAbility::ManagesChatChannelDescriptions, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $keeper = $this->transport();
        $this->assertInstanceOf(ChatChannelDescription::class, $keeper);
        $this->assertInstanceOf(MessageDestinations::class, $keeper);
        $channelId = $this->describedChatChannel();
        $this->assertNotNull($channelId, 'A transport that manages chat channel descriptions lists one.');
        $most = null;
        $listed = $keeper->listDestinations();
        foreach ($listed instanceof MessageDestinationList ? $listed->destinations : [] as $each) {
            if ($each->id === $channelId) {
                $most = $each->descriptionMaxLength;
            }
        }
        $this->assertNotNull($most, 'The chat channel is listed with the most characters its description holds.');
        $before = $keeper->getDescription($channelId);
        $this->assertIsString($before, 'It gets the description.');
        try {
            $case($keeper, $channelId, $most);
        } finally {
            $keeper->setDescription($channelId, $before);
        }
    }

    /**
     * The first channel it declares.
     */
    private function firstChannel(): MessageChannel
    {
        foreach (MessageChannel::cases() as $channel) {
            if (in_array($channel->ability(), $this->abilities(), true)) {
                return $channel;
            }
        }
        $this->fail('A transport carries at least one channel.');
    }

    /**
     * A message for the suite.
     *
     * @param  MessageChannel  $channel  Its channel.
     * @param  MessageRecipient  $to  Who it goes to.
     * @param  string  $key  Its idempotency key.
     */
    private function message(MessageChannel $channel, MessageRecipient $to, string $key): OutgoingMessage
    {
        return new OutgoingMessage($key, $channel, $to, 'A conformance message', 'This message checks that the transport carries messages.');
    }
}
