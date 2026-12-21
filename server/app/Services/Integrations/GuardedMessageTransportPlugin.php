<?php

declare(strict_types=1);

namespace App\Services\Integrations;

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
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A message transport as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard, and a message on a channel or to a type of recipient the plugin does not declare is refused
 * before the plugin is asked. A message the plugin took is answered as sent even when the call ran
 * past its time, since it would go twice if it were sent again (R101). An account is looked up only of a
 * transport that declares it finds one.
 *
 * The calls of the ability to manage a chat channel's members ({@see ChatChannelMembership}, SLK-4) go
 * through the guard too, and only to a transport that declares the ability and implements its calls: the
 * core asks before it relies on one, and a call to one that does not is a fault of the core's, which
 * throws. A chat channel created is kept when the call ran past its time, since creating it again would
 * fail on its name; an addition answers exactly the accounts asked for, or is nonsense.
 *
 * The call of the ability to post to destinations ({@see MessageDestinations}, MSG-12) goes through the
 * guard the same way, and only to a transport that declares it: a list that is not of destinations, holds
 * one twice or holds more than the most is nonsense, and so is a destination with a `descriptionMaxLength`
 * from a transport that does not declare it manages chat channel descriptions.
 *
 * The calls of the ability to keep an announcement in a chat channel's description
 * ({@see ChatChannelDescription}, MSG-12) go through the guard the same way, and only to a transport that
 * declares the ability and implements its calls; a call to one that does not throws. An answer is allowed
 * where it is a string of valid UTF-8, and anything else is nonsense. An answer that ran past its time is
 * not kept: it is a fault, answered `unavailable`, and the core gets the description again on its next run.
 */
final readonly class GuardedMessageTransportPlugin implements MessageTransportInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  MessageTransportInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private MessageTransportInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestResult|Refusal
    {
        return $this->guard->call($this->plugin, 'messageTransportInterface.selfTest', fn (): SelfTestResult|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestResult);
    }

    /**
     * Carry one message, guarded.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if (! $this->plugin->can($message->channel->ability()) || ($message->to->isDestination() && ! $this->plugin->can(MessageTransportAbility::PostsToDestinations))) {
            return new Refusal(
                RefusalCode::ChannelUnsupported,
                "The {$this->plugin->name()} plugin does not carry that type of message.",
                "The plugin does not declare that it carries {$message->channel->value} to ".($message->to->isDestination() ? 'a destination' : 'a person').'.',
            );
        }

        return $this->guard->call($this->plugin, 'messageTransportInterface.send', fn (): SentMessage|Refusal => $this->inner->send($message), static fn (mixed $answer): bool => $answer instanceof SentMessage, keepLateAnswer: true);
    }

    /**
     * Find the account of a person by their email address, guarded.
     *
     * @param  string  $email  The person's email address.
     *
     * @throws \LogicException When the plugin does not declare that it finds an account.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        if (! $this->plugin->can(MessageTransportAbility::FindsAccountByEmail)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not find accounts.");
        }

        return $this->guard->call($this->plugin, 'messageTransportInterface.findAccountByEmail', fn (): string|Refusal|null => $this->inner->findAccountByEmail($email), static fn (mixed $answer): bool => $answer === null || (is_string($answer) && trim($answer) !== ''));
    }

    /**
     * List one page of the chat channels it can manage, guarded.
     *
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channels' members.
     */
    public function listChatChannels(?string $cursor): MessageDestinationPage|Refusal
    {
        $membership = $this->membership();

        return $this->guard->call($this->plugin, 'messageTransportInterface.listChatChannels', static fn (): MessageDestinationPage|Refusal => $membership->listChatChannels($cursor), static fn (mixed $answer): bool => $answer instanceof MessageDestinationPage);
    }

    /**
     * Create a chat channel, guarded.
     *
     * @param  string  $name  Its name, as a person typed it.
     * @param  bool  $private  Whether only its members see it.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channels' members.
     */
    public function createChatChannel(string $name, bool $private): MessageDestination|ChatChannelNotCreated|Refusal
    {
        $membership = $this->membership();

        return $this->guard->call(
            $this->plugin,
            'messageTransportInterface.createChatChannel',
            static fn (): MessageDestination|ChatChannelNotCreated|Refusal => $membership->createChatChannel($name, $private),
            static fn (mixed $answer): bool => $answer instanceof MessageDestination || $answer instanceof ChatChannelNotCreated,
            keepLateAnswer: true,
        );
    }

    /**
     * Make the transport's own account a member of a chat channel, guarded.
     *
     * @param  string  $channelId  The chat channel's id.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channels' members.
     */
    public function joinChatChannel(string $channelId): ChatChannelMemberChange|Refusal
    {
        $membership = $this->membership();

        return $this->guard->call($this->plugin, 'messageTransportInterface.joinChatChannel', static fn (): ChatChannelMemberChange|Refusal => $membership->joinChatChannel($channelId), static fn (mixed $answer): bool => $answer instanceof ChatChannelMemberChange);
    }

    /**
     * List one page of a chat channel's members, guarded.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channels' members.
     */
    public function listMembers(string $channelId, ?string $cursor): ChatChannelMemberPage|Refusal
    {
        $membership = $this->membership();

        return $this->guard->call($this->plugin, 'messageTransportInterface.listMembers', static fn (): ChatChannelMemberPage|Refusal => $membership->listMembers($channelId, $cursor), static fn (mixed $answer): bool => $answer instanceof ChatChannelMemberPage);
    }

    /**
     * Add accounts to a chat channel, guarded. An answer that does not name exactly the accounts asked for is nonsense.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  list<string>  $accounts  The accounts' addresses, each once, at most {@see ChatChannelMembersAdded::MOST}.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channels' members, or no
     *                         account is given, more than the most, or one twice.
     */
    public function addMembers(string $channelId, array $accounts): ChatChannelMembersAdded|Refusal
    {
        $membership = $this->membership();
        if ($accounts === [] || count($accounts) > ChatChannelMembersAdded::MOST || count(array_unique($accounts)) !== count($accounts)) {
            throw new \LogicException('An addition names 1 to '.ChatChannelMembersAdded::MOST.' accounts, each once.');
        }

        return $this->guard->call(
            $this->plugin,
            'messageTransportInterface.addMembers',
            static fn (): ChatChannelMembersAdded|Refusal => $membership->addMembers($channelId, $accounts),
            static fn (mixed $answer): bool => $answer instanceof ChatChannelMembersAdded && $answer->answers($accounts),
        );
    }

    /**
     * Remove one account from a chat channel, guarded.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $account  The account's address.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channels' members.
     */
    public function removeMember(string $channelId, string $account): ChatChannelMemberChange|Refusal
    {
        $membership = $this->membership();

        return $this->guard->call($this->plugin, 'messageTransportInterface.removeMember', static fn (): ChatChannelMemberChange|Refusal => $membership->removeMember($channelId, $account), static fn (mixed $answer): bool => $answer instanceof ChatChannelMemberChange);
    }

    /**
     * List the destinations a post may go to, guarded.
     *
     * @return MessageDestinationList|Refusal A refusal with code `unavailable` where the plugin refused, failed or ran out of time.
     *
     * @throws \LogicException When the plugin does not declare that it posts to destinations.
     */
    public function listDestinations(): MessageDestinationList|Refusal
    {
        if (! $this->plugin->can(MessageTransportAbility::PostsToDestinations) || ! $this->inner instanceof MessageDestinations) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare postsToDestinations; ask before relying on it.");
        }
        $destinations = $this->inner;

        return $this->guard->call($this->plugin, 'messageTransportInterface.listDestinations', static fn (): MessageDestinationList|Refusal => $destinations->listDestinations(), fn (mixed $answer): bool => $this->isDestinationList($answer));
    }

    /**
     * Get the text a chat channel's description holds, guarded.
     *
     * @param  string  $channelId  The chat channel's id.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channel descriptions.
     */
    public function getDescription(string $channelId): string|Refusal
    {
        $description = $this->description();

        return $this->guard->call($this->plugin, 'messageTransportInterface.getDescription', static fn (): string|Refusal => $description->getDescription($channelId), static fn (mixed $answer): bool => self::isText($answer));
    }

    /**
     * Set the text a chat channel's description holds, guarded.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The whole text the description is to hold.
     *
     * @throws \LogicException When the plugin does not declare that it manages chat channel descriptions.
     */
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        $description = $this->description();

        return $this->guard->call($this->plugin, 'messageTransportInterface.setDescription', static fn (): string|Refusal => $description->setDescription($channelId, $text), static fn (mixed $answer): bool => self::isText($answer));
    }

    /**
     * Whether the plugin keeps an announcement in a chat channel's description: it declares the ability.
     */
    public function managesChatChannelDescriptions(): bool
    {
        return $this->plugin->can(MessageTransportAbility::ManagesChatChannelDescriptions) && $this->inner instanceof ChatChannelDescription;
    }

    /**
     * Whether the plugin manages the members of its chat channels: it declares the ability.
     */
    public function managesChatChannelMembers(): bool
    {
        return $this->plugin->can(MessageTransportAbility::ManagesChatChannelMembers) && $this->inner instanceof ChatChannelMembership;
    }

    /**
     * Whether a plugin's answer is a list of destinations a post may go to: each a destination, each once,
     * at most the most, and none with a `descriptionMaxLength` from a plugin that does not declare it manages
     * chat channel descriptions.
     *
     * @param  array<array-key, mixed>|object|scalar|null  $answer  What the plugin answered, which may be anything.
     */
    private function isDestinationList(mixed $answer): bool
    {
        if (! $answer instanceof MessageDestinationList || count($answer->destinations) > MessageDestinations::MOST_LISTED) {
            return false;
        }
        $describes = $this->managesChatChannelDescriptions();
        $seen = [];
        foreach ($answer->destinations as $destination) {
            if (isset($seen[$destination->id]) || (! $describes && $destination->descriptionMaxLength !== null)) {
                return false;
            }
            $seen[$destination->id] = true;
        }

        return true;
    }

    /**
     * The plugin as the PHP interface of the ability's calls, stopping a call to a plugin that does not
     * declare it: the core asks before it relies on one.
     *
     * @throws \LogicException When it is not declared, or the plugin does not implement the ability's PHP interface.
     */
    private function membership(): ChatChannelMembership
    {
        if (! $this->plugin->can(MessageTransportAbility::ManagesChatChannelMembers) || ! $this->inner instanceof ChatChannelMembership) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare managesChatChannelMembers; ask before relying on it.");
        }

        return $this->inner;
    }

    /**
     * Whether a plugin's answer is a text: a string of valid UTF-8.
     *
     * @param  array<array-key, mixed>|object|scalar|null  $answer  What the plugin answered, which may be anything.
     */
    private static function isText(mixed $answer): bool
    {
        return is_string($answer) && mb_check_encoding($answer, 'UTF-8');
    }

    /**
     * The plugin as the PHP interface of the calls that manage a chat channel's description, stopping a
     * call to a plugin that does not declare the ability: the core asks before it relies on one.
     *
     * @throws \LogicException When it is not declared, or the plugin does not implement the ability's PHP interface.
     */
    private function description(): ChatChannelDescription
    {
        if (! $this->plugin->can(MessageTransportAbility::ManagesChatChannelDescriptions) || ! $this->inner instanceof ChatChannelDescription) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare managesChatChannelDescriptions; ask before relying on it.");
        }

        return $this->inner;
    }
}
