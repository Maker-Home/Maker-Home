<?php

declare(strict_types=1);

namespace Tests\Support\DirectorySyncs;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\ChatChannelMembership;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Support\Refusal;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * A chat transport that keeps its channels' members, for the channels part's tests (docs/design.md INT-5,
 * SLK-1): placed as a plugin folder of the test's own, so it is found, guarded and handed out by the real
 * registry, and handing every call to the test's {@see FakeMessageTransportPlugin}, which keeps the
 * places, and the text of their persistent parts, in memory.
 */
final readonly class KeepingTransport implements ChatChannelDescription, ChatChannelMembership, MessageDestinations, MessageTransportInterface
{
    /**
     * @param  PluginContext  $context  Its name and its settings.
     * @param  KeptChatChannels  $kept  The test's places.
     */
    public function __construct(
        private PluginContext $context,
        private KeptChatChannels $kept,
    ) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, "The keeping transport {$this->context->name} is ready.");
    }

    /**
     * Carry one message.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        return $this->fake()->send($message);
    }

    /**
     * The account the test named for an email address.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): ?string
    {
        return $this->fake()->findAccountByEmail($email);
    }

    /**
     * The places a post may go to: those it keeps.
     */
    #[\Override]
    public function listDestinations(): MessageDestinationList|Refusal
    {
        return $this->fake()->listDestinations();
    }

    /**
     * The text a place's pin holds.
     *
     * @param  string  $channelId  The chat channel's id.
     */
    #[\Override]
    public function getDescription(string $channelId): string|Refusal
    {
        return $this->fake()->getDescription($channelId);
    }

    /**
     * Write a text in a place's pin.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The text.
     */
    #[\Override]
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        return $this->fake()->setDescription($channelId, $text);
    }

    /**
     * Every place it keeps.
     *
     * @param  ?string  $cursor  The page.
     */
    #[\Override]
    public function listChatChannels(?string $cursor): MessageDestinationPage|Refusal
    {
        return $this->fake()->listChatChannels($cursor);
    }

    /**
     * Create a place.
     *
     * @param  string  $name  Its name.
     * @param  bool  $private  Whether it is private.
     */
    #[\Override]
    public function createChatChannel(string $name, bool $private): MessageDestination|ChatChannelNotCreated|Refusal
    {
        return $this->fake()->createChatChannel($name, $private);
    }

    /**
     * Join a place.
     *
     * @param  string  $channelId  The chat channel's id.
     */
    #[\Override]
    public function joinChatChannel(string $channelId): ChatChannelMemberChange|Refusal
    {
        return $this->fake()->joinChatChannel($channelId);
    }

    /**
     * A place's members.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  ?string  $cursor  The page.
     */
    #[\Override]
    public function listMembers(string $channelId, ?string $cursor): ChatChannelMemberPage|Refusal
    {
        return $this->fake()->listMembers($channelId, $cursor);
    }

    /**
     * Add accounts to a place, counted.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  list<string>  $accounts  The accounts.
     */
    #[\Override]
    public function addMembers(string $channelId, array $accounts): ChatChannelMembersAdded|Refusal
    {
        $this->kept->additionCalls++;

        return $this->fake()->addMembers($channelId, $accounts);
    }

    /**
     * Remove an account from a place, counted.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $account  The account.
     */
    #[\Override]
    public function removeMember(string $channelId, string $account): ChatChannelMemberChange|Refusal
    {
        $this->kept->removals++;

        return $this->fake()->removeMember($channelId, $account);
    }

    /**
     * The test's transport in memory.
     *
     * @throws \LogicException When the test set none.
     */
    private function fake(): FakeMessageTransportPlugin
    {
        return $this->kept->fake ?? throw new \LogicException('The test sets the transport in memory first.');
    }
}
