<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\ChatChannelMembership;
use App\Contracts\Capabilities\IncomingReply;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginDetail;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\ReplyReceived;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A working message transport in memory (docs/design.md INT-5): it carries email, text and chat to a person
 * or a destination, and keeps every message it is handed, a repeated idempotency key included, since a
 * transport keeps no answer of its own (R101): a core that handed one message over twice shows two. An
 * address the test refuses is refused as the outside system would refuse it. It finds the accounts the
 * test names by their email address, and none for an address the test gives two accounts. It manages the
 * members of the chat channels a test gives it, or that it is asked to create, all on one page; it refuses
 * the accounts a test names as not allowed, and the names of chat channels a test names as not allowed,
 * and answers every call about chat channels as unavailable while a test says it is down. A post may go to
 * each chat channel it keeps, the first {@see MessageDestinations::MOST_LISTED} of them. It keeps an announcement
 * in the description of each chat channel a test gives it a text for, which holds {@see DESCRIPTION_MOST}
 * characters: a listed chat channel with one carries that most, a set stores the text as given and a get
 * answers it; a chat channel with none, or a text past the most, is refused, and both are unavailable while
 * it is down. It receives replies: a test hands it one as its outside system would ({@see hearReply()}), and
 * it hands that on to the core's handler of replies it was given, as a receiver does from the webhooks it
 * handles; the reply token of each message it carried is kept with the message.
 */
final class FakeMessageTransportPlugin implements ChatChannelDescription, ChatChannelMembership, MessageDestinations, MessageTransportInterface, PluginStatus
{
    /** The most characters a pin holds. */
    public const int DESCRIPTION_MOST = 250;

    /** Its own account, a member of every destination it creates or joins. */
    public const string OWN_ACCOUNT = 'fake-app';

    /** @var array<string, array{name: string, private: bool, members: list<string>}> The destinations it keeps, by their ids. */
    public array $chatChannels = [];

    /** @var array<string, string> The text each destination's pin holds, by the destination's id; a destination not here has none. */
    public array $descriptions = [];

    /** @var list<string> The accounts it is not allowed to add or remove. */
    public array $notAllowed = [];

    /** @var list<string> The names it is not allowed to create a destination with. */
    public array $namesNotAllowed = [];

    /** Whether every call about destinations is answered as unavailable. */
    public bool $down = false;

    /** Whether the first ask of its list of destinations, the third, the fifth and so on, are answered as unavailable, and the others as ever. */
    public bool $everyOtherChatChannelListDown = false;

    /** How many times its list of destinations was asked for, answered or not. */
    private int $chatChannelListsAsked = 0;

    /** How many destinations a page of its list of destinations holds; null for every destination on one page. */
    public ?int $chatChannelsPerPage = null;

    /** How many pages of its list of destinations it was asked for. */
    public int $chatChannelPagesRead = 0;

    /** @var list<array{message: OutgoingMessage, sent: SentMessage}> Every message it carried, in order. */
    public array $carried = [];

    /** @var list<string> The addresses it refuses. */
    private array $refused = [];

    /**
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  array<string, string|list<string>>  $accounts  The accounts it finds, by their email address; an address
     *                                                        more than one account has is given them all.
     * @param  ?MessageReplies  $replies  The core's handler of replies; null where a test hands it none.
     */
    public function __construct(
        private readonly ClockInterface $clock,
        public array $accounts = [],
        private readonly ?MessageReplies $replies = null,
    ) {}

    /**
     * Hear a reply as its outside system would send one, and hand it to the core's handler of replies.
     *
     * @param  IncomingReply  $reply  The reply.
     *
     * @throws \LogicException When it was given no handler of replies.
     */
    public function hearReply(IncomingReply $reply): ReplyReceived|Refusal
    {
        return ($this->replies ?? throw new \LogicException('The fake was given no handler of replies.'))->receive($reply);
    }

    /**
     * The channels it carries.
     *
     * @return list<MessageChannel>
     */
    public static function channels(): array
    {
        return MessageChannel::cases();
    }

    /**
     * Refuse an address from now on.
     *
     * @param  string  $address  The address.
     */
    public function refuse(string $address): void
    {
        $this->refused[] = $address;
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, 'The fake transport is ready.');
    }

    /**
     * Carry one message, every time it is handed one.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if ($message->to->address !== null && in_array($message->to->address, $this->refused, true)) {
            return new Refusal(RefusalCode::ChannelUnsupported, 'That address does not take messages.', 'The fake refuses this address.');
        }
        $sent = new SentMessage('fake-'.(count($this->carried) + 1), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
        $this->carried[] = ['message' => $message, 'sent' => $sent];

        return $sent;
    }

    /**
     * The account the test named for an email address; none for an address more than one account has.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): ?string
    {
        $found = $this->accounts[$email] ?? null;

        return is_array($found) ? null : $found;
    }

    /**
     * The chat channels it keeps, every one on one page, or {@see placesPerPage} a page where a test sets it.
     *
     * @param  ?string  $cursor  The destination in its list the page starts at, as it gave it; null for the first page.
     */
    #[\Override]
    public function listChatChannels(?string $cursor): MessageDestinationPage|Refusal
    {
        $this->chatChannelListsAsked++;
        if ($this->down || ($this->everyOtherChatChannelListDown && $this->chatChannelListsAsked % 2 === 1)) {
            return self::unavailable();
        }
        $this->chatChannelPagesRead++;
        if ($cursor !== null && ($this->chatChannelsPerPage === null || ! ctype_digit($cursor))) {
            return new Refusal(RefusalCode::InvalidArgument, 'The page asked for is not one the fake gave.', 'The fake gives its pages\' cursors alone.');
        }
        $destinations = [];
        foreach ($this->chatChannels as $id => $destination) {
            $destinations[] = new MessageDestination((string) $id, $destination['name'], $destination['private']);
        }
        if ($this->chatChannelsPerPage === null) {
            return new MessageDestinationPage($destinations, null);
        }
        $from = (int) $cursor;
        $next = $from + $this->chatChannelsPerPage;

        return new MessageDestinationPage(array_slice($destinations, $from, $this->chatChannelsPerPage), $next < count($destinations) ? (string) $next : null);
    }

    /**
     * The destinations a post may go to: the chat channels it keeps, in the order they were given, at most the most.
     */
    #[\Override]
    public function listDestinations(): MessageDestinationList|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        $destinations = [];
        foreach (array_slice($this->chatChannels, 0, self::MOST_LISTED, true) as $id => $destination) {
            $destinations[] = new MessageDestination((string) $id, $destination['name'], $destination['private'], array_key_exists((string) $id, $this->descriptions) ? self::DESCRIPTION_MOST : null);
        }

        return new MessageDestinationList($destinations, count($this->chatChannels) > self::MOST_LISTED);
    }

    /**
     * The text a chat channel's description holds.
     *
     * @param  string  $channelId  The chat channel's id.
     */
    #[\Override]
    public function getDescription(string $channelId): string|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }

        return $this->descriptions[$channelId] ?? self::noDescription('The fake keeps no description of this chat channel.');
    }

    /**
     * Store a text as a chat channel's description, and answer it as a get would.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The text.
     */
    #[\Override]
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (! array_key_exists($channelId, $this->descriptions)) {
            return self::noDescription('The fake keeps no description of this chat channel.');
        }
        if (mb_strlen($text) > self::DESCRIPTION_MOST) {
            return self::noDescription('The text is longer than the fake\'s description holds.');
        }
        $this->descriptions[$channelId] = $text;

        return $text;
    }

    /**
     * Create a chat channel with its own account in it; a name a chat channel has is taken, and a name the test names is not allowed.
     *
     * @param  string  $name  Its name.
     * @param  bool  $private  Whether it is private.
     */
    #[\Override]
    public function createChatChannel(string $name, bool $private): MessageDestination|ChatChannelNotCreated|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (in_array($name, array_column($this->chatChannels, 'name'), true)) {
            return ChatChannelNotCreated::NameTaken;
        }
        if (in_array($name, $this->namesNotAllowed, true)) {
            return ChatChannelNotCreated::NotAllowed;
        }
        $id = 'fake-destination-'.(count($this->chatChannels) + 1);
        $this->chatChannels[$id] = ['name' => $name, 'private' => $private, 'members' => [self::OWN_ACCOUNT]];

        return new MessageDestination($id, $name, $private);
    }

    /**
     * Join a chat channel it keeps; one it does not is not allowed.
     *
     * @param  string  $channelId  The chat channel's id.
     */
    #[\Override]
    public function joinChatChannel(string $channelId): ChatChannelMemberChange|Refusal
    {
        return $this->change($channelId, self::OWN_ACCOUNT, true);
    }

    /**
     * Every member of a chat channel it keeps, on one page.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  ?string  $cursor  Never given back, since there is one page.
     */
    #[\Override]
    public function listMembers(string $channelId, ?string $cursor): ChatChannelMemberPage|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (! isset($this->chatChannels[$channelId])) {
            return new Refusal(RefusalCode::ChannelUnsupported, 'The fake does not keep this chat channel.', 'The fake has no such chat channel.');
        }

        return $cursor === null ? new ChatChannelMemberPage($this->chatChannels[$channelId]['members'], null) : new Refusal(RefusalCode::InvalidArgument, 'The page asked for is not one the fake gave.', 'The fake has one page.');
    }

    /**
     * Add accounts to a chat channel, but those a test names as not allowed.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  list<string>  $accounts  The accounts, each once.
     *
     * @throws \InvalidArgumentException When no account is given, more than the most, or one twice.
     */
    #[\Override]
    public function addMembers(string $channelId, array $accounts): ChatChannelMembersAdded|Refusal
    {
        if ($accounts === [] || count($accounts) > ChatChannelMembersAdded::MOST || count(array_unique($accounts)) !== count($accounts)) {
            throw new \InvalidArgumentException('An addition names 1 to '.ChatChannelMembersAdded::MOST.' accounts, each once.');
        }
        $added = [];
        $refused = [];
        foreach ($accounts as $account) {
            $change = $this->change($channelId, $account, true);
            if ($change instanceof Refusal) {
                return $change;
            }
            if ($change === ChatChannelMemberChange::Done) {
                $added[] = $account;
            } else {
                $refused[] = $account;
            }
        }

        return new ChatChannelMembersAdded($added, $refused);
    }

    /**
     * Remove an account from a chat channel, but one a test names as not allowed.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $account  The account.
     */
    #[\Override]
    public function removeMember(string $channelId, string $account): ChatChannelMemberChange|Refusal
    {
        return $this->change($channelId, $account, false);
    }

    /**
     * Add or remove one account.
     *
     * @param  string  $destination  The destination's id.
     * @param  string  $account  The account.
     * @param  bool  $add  Whether to add it.
     */
    private function change(string $destination, string $account, bool $add): ChatChannelMemberChange|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (! isset($this->chatChannels[$destination]) || in_array($account, $this->notAllowed, true)) {
            return ChatChannelMemberChange::NotAllowed;
        }
        $members = array_values(array_diff($this->chatChannels[$destination]['members'], [$account]));
        $this->chatChannels[$destination]['members'] = $add ? [...$members, $account] : $members;

        return ChatChannelMemberChange::Done;
    }

    /**
     * The answer while it is down.
     */
    private static function unavailable(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'The fake transport is down.', 'A test says it is down.');
    }

    /**
     * The refusal of a description it cannot set or get.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function noDescription(string $why): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'The fake transport cannot keep an announcement there.', $why);
    }

    /**
     * It gives one line of detail of itself, as a plugin that declares it may.
     *
     * @return list<PluginDetail>
     */
    #[\Override]
    public function details(): array
    {
        return [new PluginDetail('Type', 'A fake transport in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
